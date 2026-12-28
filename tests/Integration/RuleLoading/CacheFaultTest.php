<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration\RuleLoading;

use PHPUnit\Framework\Attributes\DataProvider;
use Zenmanage\Cache\FileSystemCache;
use Zenmanage\Exception\CacheException;
use Zenmanage\Tests\Support\Clock;
use Zenmanage\Tests\Support\FaultyCache;

/** A cache that fails never takes an evaluation down, and never costs rules that were loaded (ZEN-1760). */
final class CacheFaultTest extends RuleLoadingTestCase
{
    /**
     * @return array<string, array{list<string>}>
     */
    public static function faults(): array
    {
        return [
            'get' => [['get']],
            'set' => [['set']],
            'delete' => [['delete']],
            'everything' => [['get', 'set', 'has', 'delete', 'clear']],
        ];
    }

    /**
     * @param list<string> $operations
     */
    #[DataProvider('faults')]
    public function testRulesThatWereLoadedAreUsed(array $operations): void
    {
        $cache = new FaultyCache();
        $cache->failOn(...$operations);
        $manager = $this->manager($cache);

        self::assertColor('1', self::withCopies($manager));
        $this->assertCount(1, $manager->all());
        $this->assertCacheProblem($operations);
        self::assertColor('1', self::withCopies($manager));
        $this->assertNoProblem();

        Clock::advance(self::HOUR + 1);
        self::assertColor('2', self::withCopies($manager));
        $this->assertCacheProblem($operations);

        // What was saved before the cache broke is still old when its time comes.
        self::assertColor($operations === ['delete'] ? '2' : '3', $this->manager($cache));
    }

    /**
     * @param list<string> $operations
     */
    #[DataProvider('faults')]
    public function testTheWaitHoldsInMemory(array $operations): void
    {
        $cache = new FaultyCache();
        $cache->failOn(...$operations);
        $this->api->fail();
        $manager = $this->manager($cache);

        self::assertColor('default', self::withCopies($manager));
        $this->logger->forgetProblems();
        Clock::advance(29);
        self::assertColor('default', self::withCopies($manager));
        $this->assertSame([], $manager->all());
        $this->assertAsked(1);
        $this->assertNoProblem('during the wait');

        $this->api->work();
        Clock::advance(2);
        self::assertColor('2', self::withCopies($manager));

        $this->api->fail();
        $this->assertRefreshFails($manager);
        $this->logger->forgetProblems();
        Clock::advance(29);
        self::assertColor('2', self::withCopies($manager));
        $this->assertAsked(3);
        $this->assertNoProblem('during the wait after a refresh');
    }

    public function testAFailedLoadAndABrokenCacheEachLogOneWarning(): void
    {
        $cache = new FaultyCache();
        $cache->failOn('get', 'set', 'delete');
        $this->api->fail();
        self::assertColor('default', self::withCopies($this->manager($cache)));

        $this->assertCount(2, $this->logger->problems);
        $this->assertStringContainsString('Failed to load rules', implode("\n", $this->logger->problems));
        $this->assertStringContainsString('cache get failed', implode("\n", $this->logger->problems));

        foreach ($this->logger->problems as $problem) {
            $this->assertStringContainsString('rules', $problem);
        }
    }

    /** A cache that goes down during an outage is not asked again for every flag. */
    public function testACacheThatBreaksDuringTheWaitIsAskedOnce(): void
    {
        $cache = new FaultyCache();
        $this->api->fail();
        $manager = $this->manager($cache);
        self::assertColor('default', $manager);
        $this->logger->forgetProblems();
        $cache->failOn('get', 'set');
        self::assertColor('default', $manager);
        $cache->calls = [];

        self::assertColor('default', self::withCopies($manager));
        $this->assertSame([], $cache->calls);
        $this->assertOneProblem('cache get failed');
        $this->assertAsked(1);
    }

    /** Only the entry of the wait can't be read: the saved rules are still used. */
    public function testRulesAreReadAlthoughTheWaitCannotBe(): void
    {
        $cache = new FaultyCache();
        self::assertColor('1', $this->manager($cache));
        $cache->before = static function (string $operation, string $key): void {
            if ($key === self::WAIT_KEY) {
                throw new \RuntimeException("{$operation} failed");
            }
        };

        self::assertColor('1', $this->manager($cache));
        $this->assertAsked(1);
    }

    /** The old rules stay in a cache that can't be written, and are not used past their time. */
    public function testRulesThatCannotBeReplacedAreNotUsedForever(): void
    {
        $cache = new FaultyCache();
        self::assertColor('1', $this->manager($cache));
        $cache->failOn('set');

        Clock::advance(self::HOUR + 1);
        self::assertColor('2', $this->manager($cache));
        self::assertColor('3', $this->manager($cache));

        $this->api->fail();
        self::assertColor('1', $this->manager($cache), 'in an outage');
        $this->assertAsked(4);

        $cache->before = null;
        $this->api->work();
        self::assertColor('5', $this->manager($cache));
        self::assertColor('5', $this->manager($cache));
    }

    /**
     * refreshRules() is often called for the requests after this one, as Laravel's webhook does. When they won't see the
     * new rules it throws, as it always did. The process itself has them.
     */
    public function testARefreshThatCannotSaveTheRulesThrowsAndUsesThem(): void
    {
        $cache = new FaultyCache();
        $manager = $this->manager($cache);
        self::assertColor('1', $manager);
        $cache->failOn('set');

        try {
            $manager->refreshRules();
            $this->fail('refreshRules() did not throw although the rules were not saved.');
        } catch (\RuntimeException $error) {
            $this->assertSame('cache set failed', $error->getMessage());
        }

        $this->assertOneProblem('cache', 'cache set failed');
        self::assertColor('2', self::withCopies($manager));
        Clock::advance(self::HOUR - 1);
        self::assertColor('2', self::withCopies($manager));
        $this->assertAsked(2, 'since nothing failed to load, there is no wait');
    }

    public function testAFileCacheWhoseDirectoryIsGone(): void
    {
        $directory = $this->directory();
        $manager = $this->manager(new FileSystemCache($directory));
        rmdir($directory);

        self::assertColor('1', self::withCopies($manager));
        $this->assertOneProblem('cache', 'Failed to write cache file');

        $this->expectException(CacheException::class);

        try {
            $manager->refreshRules();
        } finally {
            mkdir($directory);
        }
    }

    /** What PHP makes of a custom cache whose get() returns something else than text. */
    public function testACacheThatReturnsNonsense(): void
    {
        $cache = new FaultyCache();
        $cache->before = static fn (string $operation) => $operation === 'get'
            ? throw new \TypeError('get(): Return value must be of type ?string, array returned')
            : null;

        self::assertColor('1', self::withCopies($this->manager($cache)));
        $this->api->fail();
        self::assertColor('default', self::withCopies($this->manager($cache)));
        $this->assertAsked(2);
    }

    /**
     * @param list<string> $operations
     */
    private function assertCacheProblem(array $operations): void
    {
        if ($operations === ['delete']) {
            // The SDK deletes nothing, so it has nothing to say about it.
            $this->assertNoProblem();

            return;
        }

        $this->assertOneProblem('cache', "cache {$operations[0]} failed");
    }
}
