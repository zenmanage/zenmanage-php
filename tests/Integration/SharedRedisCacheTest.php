<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Predis\Client as PredisClient;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Zenmanage\Cache\Psr16CacheAdapter;
use Zenmanage\Exception\CacheException;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Rules\RuleEngine;
use Zenmanage\Tests\Support\Clock;
use Zenmanage\Tests\Support\FakeZenmanageServer;
use Zenmanage\Tests\Support\RecordingLogger;

/**
 * Several servers that share the rules in a real Redis, through Symfony's PSR-16 cache with phpredis and with Predis.
 * ZENMANAGE_TEST_REDIS_URL says where it is, such as redis://127.0.0.1:6379/5. Without it the tests are skipped, but not
 * in CI.
 */
final class SharedRedisCacheTest extends TestCase
{
    private const HOUR = 3600;
    private const THIRTY_DAYS = 30 * 24 * self::HOUR;
    private const TIME_LIMIT = 0.25;

    private FakeZenmanageServer $server;

    private RecordingLogger $logger;

    private string $token;

    /** @var list<string> */
    private array $extraKeys = [];

    protected function setUp(): void
    {
        $this->server = new FakeZenmanageServer();
        $this->logger = new RecordingLogger();

        // Its own environment, so that runs at the same time don't meet
        $this->token = 'srv_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        Clock::restart();

        if (getenv('ZENMANAGE_TEST_REDIS_URL') === false) {
            return;
        }

        $redis = self::connect('predis');

        foreach ([$this->token, "{$this->token}_other"] as $token) {
            $redis->del([$this->rulesKey($token), $this->waitKey($token)]);
        }

        foreach ($this->extraKeys as $key) {
            $redis->del([$key]);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function clients(): array
    {
        return ['phpredis' => ['phpredis'], 'Predis' => ['predis']];
    }

    #[DataProvider('clients')]
    public function testTwoServersShareOneEntry(string $client): void
    {
        $this->assertColor('1', $this->manager(self::connect($client)));
        $this->assertColor('1', $this->manager(self::connect($client)));

        $this->assertSame(1, $this->server->asked);
        $this->assertSame([], $this->logger->problems);
    }

    #[DataProvider('clients')]
    public function testTwoEnvironmentsDoNotReadEachOthersRules(string $client): void
    {
        $other = "{$this->token}_other";
        $this->assertColor('1', $this->manager(self::connect($client)));
        $this->assertColor('2', $this->manager(self::connect($client), $other), $other);
        $this->assertColor('1', $this->manager(self::connect($client)));
        $this->assertColor('2', $this->manager(self::connect($client), $other), $other);

        $this->assertSame(2, $this->server->asked);
    }

    #[DataProvider('clients')]
    public function testFlagsEvaluateWhileRedisIsDown(string $client): void
    {
        $socket = self::listen();
        $port = self::port($socket);
        fclose($socket);

        $this->assertColor('1', $this->manager(self::connect($client, "redis://127.0.0.1:{$port}")));
        $this->assertCount(1, $this->logger->problems);
        $this->assertStringContainsString('failed to save the key', $this->logger->problems[0]);
        $this->assertStringNotContainsString($this->token, $this->logger->problems[0]);
    }

    #[DataProvider('clients')]
    public function testFlagsEvaluateWhileRedisNeverAnswers(string $client): void
    {
        // The system accepts the connection, and nobody answers it
        $socket = self::listen();
        $manager = $this->manager(self::connect($client, 'redis://127.0.0.1:' . self::port($socket)));
        $start = microtime(true);

        $this->assertColor('1', $manager);
        $seconds = microtime(true) - $start;

        // Two reads, a read before the save, and the save, with some margin for a slow machine
        $this->assertGreaterThan(self::TIME_LIMIT, $seconds);
        $this->assertLessThan(4 * self::TIME_LIMIT + 1.0, $seconds);
        $this->assertCount(1, $this->logger->problems);
        fclose($socket);
    }

    #[DataProvider('clients')]
    public function testClearLeavesTheOtherKeysAlone(string $client): void
    {
        $redis = self::connect($client);
        $appKey = "app_{$this->token}";
        $this->extraKeys[] = $appKey;
        $redis->set($appKey, 'mine');
        $cache = self::cache($redis);
        $this->assertColor('1', $this->managerWith($cache));
        $this->assertSame(1, $redis->exists($this->rulesKey()));

        $cache->clear();

        $this->assertSame(0, $redis->exists($this->rulesKey()));
        $this->assertSame('mine', $redis->get($appKey));
    }

    #[DataProvider('clients')]
    public function testANewServerUsesTheSavedRulesWhileTheApiIsDown(string $client): void
    {
        Clock::stop();
        $this->assertColor('1', $this->manager(self::connect($client)));
        Clock::advance(self::HOUR + 1);
        $this->server->isDown = true;

        $this->assertColor('1', $this->manager(self::connect($client)));
        $this->assertSame(2, $this->server->asked);

        // The failed load holds the others back for 30 seconds
        $this->assertColor('1', $this->manager(self::connect($client)));
        $this->assertSame(2, $this->server->asked);
        $this->assertSame(1, self::connect($client)->exists($this->waitKey()));

        Clock::advance(31);
        $this->server->isDown = false;
        $this->assertColor('3', $this->manager(self::connect($client)));
    }

    #[DataProvider('clients')]
    public function testTheEntryIsKeptForThirtyDaysPastTheTtl(string $client): void
    {
        $redis = self::connect($client);
        $this->assertColor('1', $this->manager($redis));
        $secondsLeft = $redis->ttl($this->rulesKey());

        $this->assertIsInt($secondsLeft);
        $this->assertLessThanOrEqual(self::HOUR + self::THIRTY_DAYS, $secondsLeft);
        $this->assertGreaterThan(self::HOUR + self::THIRTY_DAYS - 60, $secondsLeft);
    }

    /** refreshRules() is often called for the other servers, so it says when they won't get the rules. */
    #[DataProvider('clients')]
    public function testARefreshThatRedisDoesNotSaveThrows(string $client): void
    {
        $socket = self::listen();
        $port = self::port($socket);
        fclose($socket);

        $this->expectException(CacheException::class);
        $this->manager(self::connect($client, "redis://127.0.0.1:{$port}"))->refreshRules();
    }

    private function manager(\Redis|PredisClient $redis, ?string $token = null): FlagManager
    {
        return $this->managerWith(self::cache($redis), $token);
    }

    private function managerWith(Psr16CacheAdapter $cache, ?string $token = null): FlagManager
    {
        return new FlagManager($this->server->client($token ?? $this->token), $cache, new RuleEngine(), self::HOUR, $this->logger);
    }

    private function assertColor(string $load, FlagManager $manager, ?string $token = null): void
    {
        $expected = ($token ?? $this->token) . " {$load}";
        $this->assertSame($expected, $manager->single('color', 'default')->asString());
    }

    private function rulesKey(?string $token = null): string
    {
        return 'zenmanage_php_rules_v1_' . $this->server->client($token ?? $this->token)->environmentHash();
    }

    private function waitKey(?string $token = null): string
    {
        return 'zenmanage_php_rules_wait_v1_' . $this->server->client($token ?? $this->token)->environmentHash();
    }

    private static function cache(\Redis|PredisClient $redis): Psr16CacheAdapter
    {
        return new Psr16CacheAdapter(new Psr16Cache(new RedisAdapter($redis)));
    }

    /** A new connection, as each server has its own. */
    private static function connect(string $client, ?string $url = null): \Redis|PredisClient
    {
        $url ??= self::redisUrl();

        if ($client === 'predis') {
            return new PredisClient($url, ['parameters' => ['timeout' => self::TIME_LIMIT, 'read_write_timeout' => self::TIME_LIMIT]]);
        }

        $parts = parse_url($url);
        self::assertIsArray($parts);
        $redis = new \Redis([
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => $parts['port'] ?? 6379,
            'connectTimeout' => self::TIME_LIMIT,
            'readTimeout' => self::TIME_LIMIT,
        ]);
        $database = (int) trim($parts['path'] ?? '', '/');

        if ($database > 0) {
            $redis->select($database);
        }

        return $redis;
    }

    private static function redisUrl(): string
    {
        $url = getenv('ZENMANAGE_TEST_REDIS_URL');

        if (is_string($url) === true && $url !== '') {
            return $url;
        }

        if (getenv('CI') !== false) {
            self::fail('ZENMANAGE_TEST_REDIS_URL is not set, and CI must run these tests.');
        }

        self::markTestSkipped('Set ZENMANAGE_TEST_REDIS_URL to run the tests with a real Redis.');
    }

    /**
     * @return resource
     */
    private static function listen()
    {
        self::redisUrl();
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);

        return $socket;
    }

    /**
     * @param resource $socket
     */
    private static function port($socket): int
    {
        $address = (string) stream_socket_get_name($socket, false);

        return (int) substr($address, (int) strrpos($address, ':') + 1);
    }
}
