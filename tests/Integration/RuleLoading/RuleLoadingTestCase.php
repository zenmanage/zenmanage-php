<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration\RuleLoading;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Zenmanage\Cache\CacheInterface;
use Zenmanage\Cache\FileSystemCache;
use Zenmanage\Cache\InMemoryCache;
use Zenmanage\Cache\NullCache;
use Zenmanage\Exception\FetchRulesException;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Flags\DefaultsCollection;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Rules\RuleEngine;
use Zenmanage\Tests\Support\Clock;
use Zenmanage\Tests\Support\FakeApi;
use Zenmanage\Tests\Support\RecordingLogger;

/**
 * What the tests of loading the rules share. The clock is stopped, so time passes only when a test says so.
 *
 * "Another request" in these tests is a new manager on the same cache: it has nothing in memory, like each request under
 * PHP-FPM. The API's rules have one flag, `color`, whose value is the number of the load it came from.
 */
abstract class RuleLoadingTestCase extends TestCase
{
    protected const HOUR = 3600;
    protected const DAY = 24 * self::HOUR;

    protected const RULES_KEY = 'zenmanage_php_rules_v1';
    protected const WAIT_KEY = 'zenmanage_php_rules_wait_v1';

    protected FakeApi $api;

    protected RecordingLogger $logger;

    /** @var list<string> */
    private array $directories = [];

    protected function setUp(): void
    {
        Clock::stop();
        $this->api = new FakeApi();
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        Clock::restart();

        foreach ($this->directories as $directory) {
            $files = glob("{$directory}/*");
            array_map(unlink(...), $files === false ? [] : $files);
            rmdir($directory);
        }
    }

    protected function manager(?CacheInterface $cache = null, int $ttl = self::HOUR, ?LoggerInterface $logger = null): FlagManager
    {
        return new FlagManager($this->api, $cache ?? new InMemoryCache(), new RuleEngine(), $ttl, $logger ?? $this->logger);
    }

    /**
     * The manager, and copies of it: with a context, with defaults, and a copy of a copy.
     *
     * @return list<FlagManager>
     */
    protected static function withCopies(FlagManager $manager): array
    {
        $scoped = $manager->withContext(Context::single('user', 'user-1'));
        $defaults = DefaultsCollection::fromArray(['another-flag' => 'x']);

        return [$manager, $scoped, $manager->withDefaults($defaults), $scoped->withDefaults($defaults)];
    }

    /**
     * Checks what `color` is for each of these managers: the number of a load, or 'default'.
     *
     * @param FlagManager|list<FlagManager> $managers
     */
    protected static function assertColor(string $expected, FlagManager|array $managers, string $when = ''): void
    {
        foreach (is_array($managers) === true ? $managers : [$managers] as $number => $manager) {
            self::assertSame($expected, $manager->single('color', 'default')->asString(), trim("{$when} (manager {$number})"));
        }
    }

    protected function assertAsked(int $times, string $when = ''): void
    {
        $this->assertSame($times, $this->api->asked, trim("How often the API was asked for the rules {$when}"));
    }

    protected function assertRefreshFails(FlagManager $manager): void
    {
        try {
            $manager->refreshRules();
        } catch (FetchRulesException $error) {
            $this->assertSame($this->api->error, $error);

            return;
        }

        $this->fail('refreshRules() did not throw although the API failed.');
    }

    /** Checks that one problem was logged since the last time, about the rules and with each of these texts. */
    protected function assertOneProblem(string ...$texts): void
    {
        $this->assertCount(1, $this->logger->problems, implode("\n", $this->logger->problems));

        foreach (['rules', ...$texts] as $text) {
            $this->assertStringContainsString($text, $this->logger->problems[0]);
        }

        $this->logger->forgetProblems();
    }

    protected function assertNoProblem(string $when = ''): void
    {
        $this->assertSame([], $this->logger->problems, $when);
    }

    protected function directory(): string
    {
        $directory = sys_get_temp_dir() . '/zenmanage-test-' . bin2hex(random_bytes(6));
        $this->directories[] = $directory;

        return $directory;
    }

    /**
     * A cache that lasts between requests, opened by each of them.
     *
     * @return \Closure(): CacheInterface
     */
    protected function lastingCache(string $backend): \Closure
    {
        if ($backend === 'filesystem') {
            $directory = $this->directory();

            return static fn (): CacheInterface => new FileSystemCache($directory);
        }

        // It stands for any custom cache that all requests share.
        $cache = new InMemoryCache();

        return static fn (): CacheInterface => $cache;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function lastingCaches(): array
    {
        return ['file cache' => ['filesystem'], 'shared cache' => ['shared']];
    }

    /**
     * @return array<string, array{CacheInterface}>
     */
    public static function cachesOfOneProcess(): array
    {
        return ['memory cache' => [new InMemoryCache()], 'null cache' => [new NullCache()]];
    }

    /** The entry under this key, as the SDK wrote it.
     *
     * @return array<array-key, mixed>
     */
    protected static function entry(CacheInterface $cache, string $key): array
    {
        $entry = json_decode((string) $cache->get($key), true);
        self::assertIsArray($entry, "The cache has no entry {$key}.");

        return $entry;
    }

    /**
     * Puts an entry in the cache, as an app or an earlier request did.
     *
     * @param array<string, mixed> $entry
     */
    protected static function store(CacheInterface $cache, string $key, array $entry): void
    {
        $cache->set($key, json_encode($entry, JSON_THROW_ON_ERROR), 365 * self::DAY);
    }
}
