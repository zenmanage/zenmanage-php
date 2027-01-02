<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Config;

use PHPUnit\Framework\TestCase;
use Zenmanage\Cache\InMemoryCache;
use Zenmanage\Config\Config;
use Zenmanage\Config\ConfigBuilder;
use Zenmanage\Exception\ConfigurationException;

final class ConfigBuilderTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->envBackup = [
            'ZENMANAGE_ENVIRONMENT_TOKEN' => getenv('ZENMANAGE_ENVIRONMENT_TOKEN'),
            'ZENMANAGE_CACHE_TTL' => getenv('ZENMANAGE_CACHE_TTL'),
            'ZENMANAGE_CACHE_BACKEND' => getenv('ZENMANAGE_CACHE_BACKEND'),
            'ZENMANAGE_CACHE_DIR' => getenv('ZENMANAGE_CACHE_DIR'),
            'ZENMANAGE_ENABLE_USAGE_REPORTING' => getenv('ZENMANAGE_ENABLE_USAGE_REPORTING'),
            'ZENMANAGE_API_ENDPOINT' => getenv('ZENMANAGE_API_ENDPOINT'),
        ];
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
    }

    public function testCreateWithDefaults(): void
    {
        $config = ConfigBuilder::create()
            ->withEnvironmentToken('srv_test')
            ->build();

        $this->assertSame('srv_test', $config->getEnvironmentToken());
        $this->assertSame(3600, $config->getCacheTtl());
        $this->assertSame('memory', $config->getCacheBackend());
        $this->assertTrue($config->isUsageReportingEnabled());
    }

    public function testCreateWithCustomValues(): void
    {
        $config = ConfigBuilder::create()
            ->withEnvironmentToken('srv_test')
            ->withCacheTtl(7200)
            ->withCacheBackend('filesystem')
            ->withCacheDirectory('/tmp/test')
            ->withUsageReporting(true)
            ->withApiEndpoint('https://custom.api.com')
            ->withSdkVersion('9.9.9')
            ->withClientAgent('zenmanage-laravel')
            ->build();

        $this->assertSame('srv_test', $config->getEnvironmentToken());
        $this->assertSame(7200, $config->getCacheTtl());
        $this->assertSame('filesystem', $config->getCacheBackend());
        $this->assertSame('/tmp/test', $config->getCacheDirectory());
        $this->assertTrue($config->isUsageReportingEnabled());
        $this->assertSame('https://custom.api.com', $config->getApiEndpoint());
        $this->assertSame('9.9.9', $config->getSdkVersion());
        $this->assertSame('zenmanage-laravel', $config->getClientAgent());
    }

    public function testMissingEnvironmentToken(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Environment token is required');

        ConfigBuilder::create()->build();
    }

    public function testInvalidCacheBackend(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Invalid cache backend');

        ConfigBuilder::create()
            ->withEnvironmentToken('srv_test')
            ->withCacheBackend('invalid')
            ->build();
    }

    public function testFilesystemCacheRequiresDirectory(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Cache directory is required');

        ConfigBuilder::create()
            ->withEnvironmentToken('srv_test')
            ->withCacheBackend('filesystem')
            ->build();
    }

    public function testDisableUsageReporting(): void
    {
        $config = ConfigBuilder::create()
            ->withEnvironmentToken('srv_test')
            ->withUsageReporting(false)
            ->build();

        $this->assertFalse($config->isUsageReportingEnabled());
    }

    public function testFromEnvironmentAppliesAllVariables(): void
    {
        putenv('ZENMANAGE_ENVIRONMENT_TOKEN=srv_env');
        putenv('ZENMANAGE_CACHE_TTL=1800');
        putenv('ZENMANAGE_CACHE_BACKEND=filesystem');
        putenv('ZENMANAGE_CACHE_DIR=/tmp/cache-dir');
        putenv('ZENMANAGE_ENABLE_USAGE_REPORTING=true');
        putenv('ZENMANAGE_API_ENDPOINT=https://env.example.com');

        $config = ConfigBuilder::fromEnvironment()->build();

        $this->assertSame('srv_env', $config->getEnvironmentToken());
        $this->assertSame(1800, $config->getCacheTtl());
        $this->assertSame('filesystem', $config->getCacheBackend());
        $this->assertSame('/tmp/cache-dir', $config->getCacheDirectory());
        $this->assertTrue($config->isUsageReportingEnabled());
        $this->assertSame('https://env.example.com', $config->getApiEndpoint());
        $this->assertNull($config->getSdkVersion());
        $this->assertNull($config->getClientAgent());
    }

    public function testFromEnvironmentFallsBackToDefaults(): void
    {
        putenv('ZENMANAGE_ENVIRONMENT_TOKEN=srv_env_default');
        putenv('ZENMANAGE_CACHE_TTL');
        putenv('ZENMANAGE_CACHE_BACKEND');
        putenv('ZENMANAGE_CACHE_DIR');
        putenv('ZENMANAGE_ENABLE_USAGE_REPORTING');
        putenv('ZENMANAGE_API_ENDPOINT');

        $config = ConfigBuilder::fromEnvironment()->build();

        $this->assertSame('srv_env_default', $config->getEnvironmentToken());
        $this->assertSame(3600, $config->getCacheTtl());
        $this->assertSame('memory', $config->getCacheBackend());
        $this->assertNull($config->getCacheDirectory());
        $this->assertTrue($config->isUsageReportingEnabled());
        $this->assertSame('https://api.zenmanage.com', $config->getApiEndpoint());
        $this->assertNull($config->getSdkVersion());
        $this->assertNull($config->getClientAgent());
    }

    public function testCaseSensitiveServerKeyPrefixIsRequired(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Expected a case-sensitive server key prefixed with srv_.');

        ConfigBuilder::create()
            ->withEnvironmentToken('SRV_uppercase_prefix')
            ->build();
    }

    public function testClientKeyIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Unsupported key type for PHP SDK: client key provided (cli_).');

        ConfigBuilder::create()
            ->withEnvironmentToken('cli_client_test')
            ->build();
    }

    public function testMobileKeyIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Unsupported key type for PHP SDK: mobile key provided (mob_).');

        ConfigBuilder::create()
            ->withEnvironmentToken('mob_mobile_test')
            ->build();
    }

    public function testNonServerKeyPrefixIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Expected a case-sensitive server key prefixed with srv_.');

        ConfigBuilder::create()
            ->withEnvironmentToken('tok_legacy_test')
            ->build();
    }

    public function testWithCache(): void
    {
        $cache = new InMemoryCache();
        $config = ConfigBuilder::create()->withEnvironmentToken('srv_test')->withCache($cache)->build();

        $this->assertSame($cache, $config->getCache());
        $this->assertNull(ConfigBuilder::create()->withEnvironmentToken('srv_test')->build()->getCache());
    }

    public function testACacheGoesBeforeTheCacheBackend(): void
    {
        $builder = ConfigBuilder::create()->withEnvironmentToken('srv_test')->withCache(new InMemoryCache());

        $this->assertSame('filesystem', $builder->withCacheBackend('filesystem')->build()->getCacheBackend());
        $this->assertSame('laravel', $builder->withCacheBackend('laravel')->build()->getCacheBackend());
    }

    public function testTheCacheIsTheLastArgumentOfConfig(): void
    {
        $config = new Config('srv_test', 60, 'memory', null, false, 'https://api.example.com', '1.0.0', 'agent', $cache = new InMemoryCache());

        $this->assertSame('agent', $config->getClientAgent());
        $this->assertSame($cache, $config->getCache());
    }
}
