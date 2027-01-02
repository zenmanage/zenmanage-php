<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zenmanage\Cache\FileSystemCache;
use Zenmanage\Config\ConfigBuilder;
use Zenmanage\Exception\FetchRulesException;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Rules\RuleEngine;
use Zenmanage\Tests\Support\FakeApi;
use Zenmanage\Tests\Support\FakeZenmanageServer;
use Zenmanage\Tests\Support\FaultyCache;
use Zenmanage\Zenmanage;

/** Under which keys the rules are cached: one pair for each environment, whatever the cache. */
final class RulesKeyTest extends TestCase
{
    private const SERVER_HASH = '941a0698b77d0343';

    /**
     * The first two rows are the test vector of every SDK.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function environments(): array
    {
        $endpoint = FakeZenmanageServer::ENDPOINT;

        return [
            'server key' => [$endpoint, 'srv_test_token', self::SERVER_HASH],
            'client key' => [$endpoint, 'cli_test_token', '66b06730c1ffcb45'],
            'trailing slash' => ["{$endpoint}/", 'srv_test_token', self::SERVER_HASH],
            'several trailing slashes' => ["{$endpoint}//", 'srv_test_token', self::SERVER_HASH],
        ];
    }

    #[DataProvider('environments')]
    public function testTheKeysHaveAHashOfTheEnvironment(string $endpoint, string $token, string $hash): void
    {
        $server = new FakeZenmanageServer();
        $cache = new FaultyCache();
        $manager = new FlagManager($server->client($token, $endpoint), $cache, new RuleEngine(), 3600);
        $manager->all();
        $server->isDown = true;

        try {
            $manager->refreshRules();
            $this->fail('refreshRules() did not throw although the API is down.');
        } catch (FetchRulesException) {
            $this->assertSame(["zenmanage_php_rules_v1_{$hash}", "zenmanage_php_rules_wait_v1_{$hash}"], array_keys($cache->lifetimes));
        }
    }

    public function testAnotherEndpointIsAnotherEnvironment(): void
    {
        $server = new FakeZenmanageServer();
        $hash = $server->client('srv_test_token', 'https://api.example.com')->environmentHash();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $hash);
        $this->assertNotSame(self::SERVER_HASH, $hash);
    }

    /** The app's cache has the rules already, so nothing asks the API. */
    public function testZenmanageUsesTheCacheOfTheApp(): void
    {
        $cache = new FaultyCache();
        $cache->set('zenmanage_php_rules_v1_' . self::SERVER_HASH, json_encode(FakeApi::file('mine'), JSON_THROW_ON_ERROR));
        $config = ConfigBuilder::create()
            ->withEnvironmentToken('srv_test_token')
            ->withUsageReporting(false)
            ->withCache($cache)
            ->build();

        $this->assertSame('mine', (new Zenmanage($config))->flags()->single('color', 'default')->asString());
        $this->assertContains('get zenmanage_php_rules_wait_v1_' . self::SERVER_HASH, $cache->calls);
    }

    public function testTheFileCacheHasTheSameKeys(): void
    {
        $directory = sys_get_temp_dir() . '/zenmanage-test-' . bin2hex(random_bytes(6));
        $cache = new FileSystemCache($directory);
        $cache->set('zenmanage_php_rules_v1_' . self::SERVER_HASH, json_encode(FakeApi::file('mine'), JSON_THROW_ON_ERROR));
        $config = ConfigBuilder::create()
            ->withEnvironmentToken('srv_test_token')
            ->withUsageReporting(false)
            ->withCacheBackend('filesystem')
            ->withCacheDirectory($directory)
            ->build();

        try {
            $this->assertSame('mine', (new Zenmanage($config))->flags()->single('color', 'default')->asString());
        } finally {
            $cache->clear();
            rmdir($directory);
        }
    }
}
