<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration\RuleLoading;

use PHPUnit\Framework\Attributes\DataProvider;
use Zenmanage\Cache\CacheInterface;
use Zenmanage\Cache\InMemoryCache;
use Zenmanage\Exception\EvaluationException;
use Zenmanage\Flags\DefaultsCollection;
use Zenmanage\Tests\Support\Clock;
use Zenmanage\Tests\Support\FakeApi;

/** After a failed load no evaluation asks for the rules for a while, in this request or the next (ZEN-1760). */
final class WaitTest extends RuleLoadingTestCase
{
    /**
     * @return array<string, array{int, int}> a cache TTL, and the wait that goes with it
     */
    public static function waits(): array
    {
        return [
            'an hour' => [self::HOUR, 30],
            'exactly 30 seconds' => [30, 30],
            '10 seconds' => [10, 10],
            'no TTL' => [0, 30],
        ];
    }

    #[DataProvider('waits')]
    public function testTheWaitAfterAFailedFirstLoad(int $ttl, int $wait): void
    {
        $this->api->fail();
        $managers = self::withCopies($this->manager(ttl: $ttl));

        self::assertColor('default', $managers);
        Clock::advance($wait - 1);
        self::assertColor('default', $managers);
        $this->assertAsked(1, 'a second before the end of the wait');

        Clock::advance(2);
        self::assertColor('default', $managers);
        $this->assertAsked(2, 'a second after the wait');

        $this->api->work();
        Clock::advance($wait + 1);
        self::assertColor('3', $managers);
    }

    #[DataProvider('waits')]
    public function testTheWaitLastsBetweenRequests(int $ttl, int $wait): void
    {
        foreach (self::lastingCaches() as [$backend]) {
            $this->api = new FakeApi();
            $this->api->fail();
            $open = $this->lastingCache($backend);
            self::assertColor('default', self::withCopies($this->manager($open(), $ttl)), $backend);

            foreach ([1, $wait - 2] as $seconds) {
                Clock::advance($seconds);
                self::assertColor('default', self::withCopies($this->manager($open(), $ttl)), $backend);
            }

            $this->assertAsked(1, "a second before the end of the wait, {$backend}");

            Clock::advance(2);
            self::assertColor('default', self::withCopies($this->manager($open(), $ttl)), $backend);
            $this->assertAsked(2, "a second after the wait, {$backend}");
        }
    }

    /** A request that waits because of an earlier one stops waiting at the same time as that one. */
    public function testALaterRequestOnlyWaitsForTheRestOfTheWait(): void
    {
        $this->api->fail();
        $cache = new InMemoryCache();
        self::assertColor('default', $this->manager($cache));
        Clock::advance(20);
        $later = $this->manager($cache);
        self::assertColor('default', $later);

        Clock::advance(9);
        self::assertColor('default', $later);
        $this->assertAsked(1);

        Clock::advance(2);
        self::assertColor('default', $later);
        $this->assertAsked(2);
    }

    #[DataProvider('cachesOfOneProcess')]
    public function testTheWaitHoldsWithoutALastingCache(CacheInterface $cache): void
    {
        $this->api->fail();
        $manager = $this->manager($cache);
        self::assertColor('default', self::withCopies($manager));
        Clock::advance(29);
        self::assertColor('default', self::withCopies($manager));
        $this->assertAsked(1);

        // After the wait, and with rules too.
        $this->api->work();
        Clock::advance(2);
        self::assertColor('2', self::withCopies($manager));
        $this->api->fail();
        Clock::advance(self::HOUR + 1);
        self::assertColor('2', self::withCopies($manager));
        Clock::advance(29);
        self::assertColor('2', self::withCopies($manager));
        $this->assertAsked(3);
    }

    public function testAllWaitsToo(): void
    {
        $this->api->fail();
        $cache = new InMemoryCache();
        $defaults = DefaultsCollection::fromArray(['color' => 'default']);

        foreach ([$this->manager($cache), $this->manager($cache)] as $manager) {
            for ($call = 0; $call < 3; $call++) {
                $this->assertSame([], $manager->all());
                $flags = $manager->withDefaults($defaults)->all();
                $this->assertCount(1, $flags);
                $this->assertSame('default', $flags[0]->asString());
            }
        }

        $this->assertAsked(1);
    }

    /** The file cache keeps an entry up to a second too long, so the wait can't go by when the cache drops it. */
    #[DataProvider('lastingCaches')]
    public function testTheWaitEndsByTheTimeInTheEntry(string $backend): void
    {
        $this->api->fail();
        $open = $this->lastingCache($backend);
        self::assertColor('default', $this->manager($open()));

        Clock::advance(30);
        self::assertNotNull($open()->get(self::WAIT_KEY), 'The cache still has the entry.');
        self::assertColor('default', $this->manager($open()));
        $this->assertAsked(2);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableWaits(): array
    {
        // The stopped clock says 1,800,000,000.25.
        return [
            'nothing' => [''],
            'half an entry' => ['{"until":18000000'],
            'not an object' => ['1800000020'],
            'a list' => ['[1800000020]'],
            'no end' => ['{"error":"x"}'],
            'text' => ['{"until":"1800000020"}'],
            'true' => ['{"until":true}'],
            'null' => ['{"until":null}'],
            'an object' => ['{"until":{"a":1}}'],
            'an infinite number' => ['{"until":1e999}'],
            'in the past' => ['{"until":1700000000}'],
            'just over' => ['{"until":1800000000}'],
            'further away than any wait' => ['{"until":1800000031}'],
            'a year away' => ['{"until":1831536000}'],
        ];
    }

    #[DataProvider('unusableWaits')]
    public function testAWaitThatMakesNoSenseDoesNotBlockLoads(string $entry): void
    {
        $cache = new InMemoryCache();
        $cache->set(self::WAIT_KEY, $entry);

        self::assertColor('1', $this->manager($cache));
    }

    public function testAClockThatWasSetBackDoesNotProlongTheWait(): void
    {
        $this->api->fail();
        $cache = new InMemoryCache();
        $manager = $this->manager($cache);
        self::assertColor('default', $manager);

        Clock::setWallClock(-self::HOUR);
        self::assertColor('default', $manager);
        $this->assertAsked(1, 'in the process that waits');
        self::assertColor('default', $this->manager($cache));
        $this->assertAsked(2, 'in the next request');
        self::assertColor('default', $this->manager($cache));
        $this->assertAsked(2, 'in the request after that, which waits again');

        Clock::advance(31);
        self::assertColor('default', $manager);
        $this->assertAsked(3);
    }

    public function testAClockThatWasSetForwardDoesNotEndTheWaitOfAProcess(): void
    {
        $this->api->fail();
        $manager = $this->manager();
        self::assertColor('default', $manager);

        Clock::setWallClock(self::DAY);
        Clock::advance(29);
        self::assertColor('default', $manager);
        $this->assertAsked(1);
    }

    /** A load that works in one process ends the wait of all, and this one had no rules yet. */
    #[DataProvider('lastingCaches')]
    public function testRulesFromAnotherProcessEndTheWait(string $backend): void
    {
        $this->api->fail();
        $open = $this->lastingCache($backend);
        $waiting = $this->manager($open());
        self::assertColor('default', self::withCopies($waiting));

        $this->api->work();
        Clock::advance(5);
        $this->manager($open())->refreshRules();

        self::assertColor('2', self::withCopies($this->manager($open())), 'a new request');
        self::assertColor('2', self::withCopies($waiting), 'the process that waits');
        $this->assertAsked(2);

        // They are good for their TTL, not for what is left of the wait.
        Clock::advance(self::HOUR - 10);
        self::assertColor('2', [$waiting, $this->manager($open())]);
        $this->assertAsked(2);
    }

    /** A process that waits with old rules uses the newer ones of another when its wait is over, without asking. */
    public function testRulesFromAnotherProcessAreUsedAfterTheWait(): void
    {
        $cache = new InMemoryCache();
        $waiting = $this->manager($cache);
        self::assertColor('1', $waiting);
        Clock::advance(self::HOUR + 1);
        $this->api->fail();
        self::assertColor('1', $waiting);

        $this->api->work();
        $this->manager($cache)->refreshRules();
        Clock::advance(31);
        self::assertColor('3', $waiting);
        $this->assertAsked(3);
    }

    /** The wait of another process counts at the moment this one would load. */
    public function testAReloadWaitsWhenAnotherProcessJustFailed(): void
    {
        $cache = new InMemoryCache();
        $first = $this->manager($cache);
        self::assertColor('1', $first);
        $second = $this->manager($cache);
        self::assertColor('1', $second);

        $this->api->fail();
        Clock::advance(self::HOUR + 1);
        self::assertColor('1', $first);
        self::assertColor('1', $second);
        $this->assertAsked(2);
        $this->assertCount(1, $this->logger->problems);

        Clock::advance(31);
        self::assertColor('1', [$first, $second]);
        $this->assertAsked(3);
    }

    public function testARefreshIgnoresTheWaitAndEndsIt(): void
    {
        $this->api->fail();
        $cache = new InMemoryCache();
        $manager = $this->manager($cache);
        self::assertColor('default', $manager);

        $this->api->work();
        $manager->refreshRules();
        self::assertColor('2', self::withCopies($manager));
        self::assertColor('2', self::withCopies($this->manager($cache)));

        Clock::advance(self::HOUR - 1);
        self::assertColor('2', $manager);
        $this->assertAsked(2);
    }

    public function testARefreshInAnotherRequestIgnoresTheWait(): void
    {
        $this->api->fail();
        $cache = new InMemoryCache();
        self::assertColor('default', $this->manager($cache));

        $this->api->work();
        $this->manager($cache)->refreshRules();
        self::assertColor('2', $this->manager($cache));
        $this->assertAsked(2);
    }

    public function testSingleNamesTheLoadErrorWhenThereIsNoDefault(): void
    {
        $this->api->fail();
        $cache = new InMemoryCache();
        $manager = $this->manager($cache);

        foreach (['the load' => $manager, 'the wait' => $manager, 'a copy' => self::withCopies($manager)[3]] as $when => $flags) {
            $error = self::errorOf(static fn () => $flags->single('color'));
            $this->assertSame('Flag not found: color (rules failed to load: Failed to fetch rules from API after 3 attempts)', $error->getMessage(), $when);
            $this->assertSame($this->api->error, $error->getPrevious(), $when);
        }

        // The next request has the reason, and not the exception.
        $error = self::errorOf(fn () => $this->manager($cache)->single('color'));
        $this->assertSame('Flag not found: color (rules failed to load: Failed to fetch rules from API after 3 attempts)', $error->getMessage());

        $this->api->work();
        $manager->refreshRules();
        $error = self::errorOf(static fn () => $manager->single('missing'));
        $this->assertSame('Flag not found: missing', $error->getMessage());
        $this->assertNull($error->getPrevious());
        $this->assertAsked(2);
    }

    /**
     * @return array<string, array{\Throwable}>
     */
    public static function loadErrors(): array
    {
        return [
            'an exception' => [new \RuntimeException('no route')],
            'an exception without a message' => [new \LogicException()],
            'a type error' => [new \TypeError('must be of type string')],
            'text that is not UTF-8' => [new \RuntimeException("caf\xE9")],
        ];
    }

    /** Whatever a load throws, it failed, and the state is as after any other failure. */
    #[DataProvider('loadErrors')]
    public function testAnythingALoadThrowsIsAFailedLoad(\Throwable $error): void
    {
        $this->api->error = $error;
        $cache = new InMemoryCache();
        $manager = $this->manager($cache);

        self::assertColor('default', self::withCopies($manager));
        self::assertColor('default', self::withCopies($this->manager($cache)));
        $this->assertAsked(1);
        $this->assertOneProblem($error->getMessage() === '' ? 'LogicException' : 'Failed to load');
        $this->assertSame($error, self::errorOf(static fn () => $manager->single('color'))->getPrevious());

        $this->api->work();
        Clock::advance(31);
        self::assertColor('2', self::withCopies($manager));
        self::assertColor('2', $this->manager($cache));
    }

    private static function errorOf(\Closure $call): EvaluationException
    {
        try {
            $call();
        } catch (EvaluationException $error) {
            return $error;
        }

        self::fail('Nothing was thrown for a missing flag without a default.');
    }
}
