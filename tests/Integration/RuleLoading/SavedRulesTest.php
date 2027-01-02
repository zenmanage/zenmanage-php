<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration\RuleLoading;

use PHPUnit\Framework\Attributes\DataProvider;
use Zenmanage\Cache\InMemoryCache;
use Zenmanage\Tests\Support\Clock;
use Zenmanage\Tests\Support\FakeApi;
use Zenmanage\Tests\Support\FaultyCache;

/**
 * The cache keeps the rules for 30 days past the TTL, for requests during an outage (ZEN-1760). They are saved by the SDK
 * itself here, unless a test says otherwise.
 */
final class SavedRulesTest extends RuleLoadingTestCase
{
    /**
     * @return iterable<string, array{string, int}>
     */
    public static function agesPastTheTtl(): iterable
    {
        foreach (self::lastingCaches() as $name => [$backend]) {
            yield "just past the TTL, {$name}" => [$backend, self::HOUR + 1];
            yield "almost 30 days past it, {$name}" => [$backend, self::HOUR + 30 * self::DAY - 60];
        }
    }

    #[DataProvider('agesPastTheTtl')]
    public function testSavedRulesServeRequestsInAnOutage(string $backend, int $age): void
    {
        $open = $this->lastingCache($backend);
        self::assertColor('1', $this->manager($open()));
        Clock::advance($age);
        $this->api->fail();

        self::assertColor('1', self::withCopies($this->manager($open())), 'the request that asks the API first');
        $this->assertAsked(2);
        $this->assertOneProblem('Failed to load rules', 'old rules');

        Clock::advance(29);
        self::assertColor('1', self::withCopies($this->manager($open())), 'a request during the wait');
        $this->assertAsked(2);
        $this->assertNoProblem();

        $this->api->work();
        Clock::advance(2);
        self::assertColor('3', self::withCopies($this->manager($open())), 'a request after the outage');
    }

    #[DataProvider('agesPastTheTtl')]
    public function testSavedRulesPastTheTtlAreNotUsedWhenTheApiWorks(string $backend, int $age): void
    {
        $open = $this->lastingCache($backend);
        self::assertColor('1', $this->manager($open()));
        Clock::advance($age);

        self::assertColor('2', self::withCopies($this->manager($open())));
        self::assertColor('2', self::withCopies($this->manager($open())));
        $this->assertAsked(2);
    }

    #[DataProvider('lastingCaches')]
    public function testSavedRulesAreGoneAfter30Days(string $backend): void
    {
        $open = $this->lastingCache($backend);
        self::assertColor('1', $this->manager($open()));
        Clock::advance(self::HOUR + 30 * self::DAY + 2);
        $this->api->fail();
        self::assertColor('default', $this->manager($open()));
        $this->assertOneProblem('defaults');

        $this->api->work();
        Clock::advance(31);
        self::assertColor('3', $this->manager($open()));
    }

    #[DataProvider('lastingCaches')]
    public function testSavedRulesAreUsedForTheRestOfTheirTtl(string $backend): void
    {
        $open = $this->lastingCache($backend);
        self::assertColor('1', $this->manager($open()));
        Clock::advance(3000);
        $later = $this->manager($open());
        self::assertColor('1', $later);

        Clock::advance(599);
        self::assertColor('1', $later);
        $this->assertAsked(1);
        Clock::advance(2);
        self::assertColor('2', $later);
    }

    /** The load of this process failed, and another one saved newer rules while it ran. */
    public function testRulesSavedDuringALoadThatFailsAreUsed(): void
    {
        $cache = new InMemoryCache();
        $this->api->fail();
        $this->api->during = static function () use ($cache): void {
            Clock::advance(10);
            self::store($cache, self::RULES_KEY, FakeApi::file('from another process') + ['zenmanage_asked_at' => Clock::wall()]);
            Clock::advance(10);
        };

        $manager = $this->manager($cache);
        self::assertColor('from another process', self::withCopies($manager));
        Clock::advance(self::HOUR - 20);
        self::assertColor('from another process', self::withCopies($manager));
        $this->assertAsked(1);
    }

    /** Two processes can load at once, and the one that asked first can be the last to get its answer. */
    #[DataProvider('lastingCaches')]
    public function testAnOlderAnswerDoesNotReplaceNewerSavedRules(string $backend): void
    {
        $cache = $this->lastingCache($backend);
        $slow = $this->manager($cache());
        $this->api->during = function () use ($cache): void {
            $this->api->during = null;
            Clock::advance(20);
            $this->manager($cache())->refreshRules();
            Clock::advance(5);
        };

        // The slow process has seen the newer rules by then, so it uses them too.
        self::assertColor('2', $slow);
        self::assertColor('2', $this->manager($cache()));
        $this->assertAsked(2);

        // Their TTL counts from when they were asked for, for both.
        Clock::advance(self::HOUR - 6);
        self::assertColor('2', [$slow, $this->manager($cache())]);
        Clock::advance(2);
        self::assertColor('3', [$slow, $this->manager($cache())]);
        $this->assertNoProblem();
    }

    /** The same for a refresh: it succeeds, with the rules of the process that asked after it. */
    public function testAnOlderRefreshDoesNotReplaceNewerSavedRules(): void
    {
        $cache = new InMemoryCache();
        $slow = $this->manager($cache);
        self::assertColor('1', $slow);
        $this->api->during = function () use ($cache): void {
            $this->api->during = null;
            Clock::advance(1);
            $this->manager($cache)->refreshRules();
        };
        $slow->refreshRules();
        $this->assertAsked(3);
        self::assertColor('3', [$slow, $this->manager($cache)]);
        $this->assertNoProblem();
    }

    /** A cache has no lock, so an older answer can still be saved in the moment between that check and the save. */
    public function testOlderRulesThatWereSavedLastAreUsedForOneTtlAtMost(): void
    {
        $cache = new InMemoryCache();
        self::assertColor('1', $this->manager($cache));
        $older = self::entry($cache, self::RULES_KEY);
        Clock::advance(20);
        $this->manager($cache)->refreshRules();
        self::store($cache, self::RULES_KEY, $older);
        self::assertColor('1', $this->manager($cache));

        // Their TTL counts from when the slow process asked for them.
        Clock::advance(self::HOUR - 21);
        self::assertColor('1', $this->manager($cache));
        Clock::advance(2);
        self::assertColor('3', $this->manager($cache));
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function lifetimes(): array
    {
        return [
            'an hour' => [self::HOUR, self::HOUR + 30 * self::DAY],
            '10 seconds' => [10, 10 + 30 * self::DAY],
            'no TTL' => [0, 30 * self::DAY],
            'the longest there is' => [PHP_INT_MAX, PHP_INT_MAX],
        ];
    }

    #[DataProvider('lifetimes')]
    public function testTheLifetimeGivenToTheCache(int $ttl, int $lifetime): void
    {
        $cache = new FaultyCache();
        $manager = $this->manager($cache, $ttl);
        self::assertColor('1', $manager);
        $this->assertSame([self::RULES_KEY => $lifetime], $cache->lifetimes);

        // That a refresh failed has to be known for as long as the rules it was to replace are there.
        $this->api->fail();
        $this->assertRefreshFails($manager);
        $this->assertSame([self::RULES_KEY => $lifetime, self::WAIT_KEY => $lifetime], $cache->lifetimes);
        $this->assertOneProblem('Failed to load rules');
    }

    public function testWhatIsInTheCache(): void
    {
        $cache = new InMemoryCache();
        $askedAt = Clock::wall();
        $this->api->during = static fn () => Clock::advance(7);
        $manager = $this->manager($cache);
        self::assertColor('1', $manager);

        $rules = self::entry($cache, self::RULES_KEY);
        $this->assertSame(['version', 'flags', 'zenmanage_asked_at'], array_keys($rules));
        $this->assertSame($askedAt, $rules['zenmanage_asked_at']);
        $this->assertNull($cache->get(self::WAIT_KEY));

        $askedAt = Clock::wall();
        $this->api->fail();
        $this->assertRefreshFails($manager);
        $this->assertSame([
            'until' => $askedAt + 7 + 30,
            'refresh_failed_at' => $askedAt,
            'error' => 'Failed to fetch rules from API after 3 attempts',
        ], self::entry($cache, self::WAIT_KEY));
    }

    /** They may hold another environment's rules, or some that this release reads wrongly. */
    #[DataProvider('lastingCaches')]
    public function testTheKeysOfOlderReleasesAreNeitherReadNorWritten(string $backend): void
    {
        $open = $this->lastingCache($backend);
        $old = json_encode(FakeApi::file('old'), JSON_THROW_ON_ERROR);
        $oldKeys = ['zenmanage_rules', 'zenmanage_rules_v2', 'zenmanage_rules_v3', 'zenmanage_rules_wait'];

        foreach ($oldKeys as $key) {
            $open()->set($key, $old, self::HOUR);
        }

        self::assertColor('1', $this->manager($open()));
        $this->manager($open())->refreshRules();

        foreach ($oldKeys as $key) {
            $this->assertSame($old, $open()->get($key));
        }
    }

    /** An app can put a rules file in the cache itself. */
    #[DataProvider('lastingCaches')]
    public function testAnEntryWithoutATimeCountsAsNew(string $backend): void
    {
        $open = $this->lastingCache($backend);
        self::store($open(), self::RULES_KEY, FakeApi::file('mine'));
        $manager = $this->manager($open());
        self::assertColor('mine', self::withCopies($manager));
        self::assertColor('mine', $this->manager($open(), 0), 'without a TTL');
        Clock::advance(self::HOUR - 1);
        self::assertColor('mine', self::withCopies($manager));
        $this->assertAsked(0);

        // The process that has it loads the rules after the TTL, and does not take the same entry again.
        Clock::advance(2);
        self::assertColor('1', self::withCopies($manager));
        self::assertColor('1', self::withCopies($this->manager($open())));
    }

    public function testAnEntryWithoutATimeAfterAFailedRefresh(): void
    {
        $cache = new InMemoryCache();
        self::store($cache, self::RULES_KEY, FakeApi::file('mine'));
        $this->api->fail();
        $this->assertRefreshFails($this->manager($cache));
        self::assertColor('mine', $this->manager($cache), 'during the wait');

        Clock::advance(31);
        self::assertColor('mine', $this->manager($cache), 'after a load that failed as well');
        $this->assertAsked(2);
        $this->api->work();
        Clock::advance(31);
        self::assertColor('3', $this->manager($cache));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function timesThatMakeNoSense(): array
    {
        return [
            'text' => ['1800000000'],
            'true' => [true],
            'a list' => [[1_800_000_000]],
            'two minutes from now' => [1_800_000_120],
            'a year from now' => [1_831_536_000],
            'long ago' => [-1],
        ];
    }

    /** With the clock set back, saved rules could seem new for years. They count as old, so the API is asked first. */
    #[DataProvider('timesThatMakeNoSense')]
    public function testAnEntryWithATimeThatMakesNoSenseCountsAsOld(mixed $time): void
    {
        $cache = new InMemoryCache();
        self::store($cache, self::RULES_KEY, FakeApi::file('saved') + ['zenmanage_asked_at' => $time]);
        $this->api->fail();
        self::assertColor('saved', $this->manager($cache), 'in an outage');
        $this->assertAsked(1);

        $this->api->work();
        Clock::advance(31);
        self::assertColor('2', $this->manager($cache));
        self::assertColor('2', $this->manager($cache));
        $this->assertAsked(2);
    }

    /**
     * @return array<string, array{list<int>, bool, bool}>
     */
    public static function clocksThatWereSetBack(): array
    {
        return [
            'a little, and the rules can be saved' => [[-20], false, false],
            'a little' => [[-20], true, false],
            'a little, before two refreshes' => [[-20, 0], true, false],
            'hours' => [[-7200], true, false],
            'hours, twice' => [[-7200, 10800, -7200], true, false],
            'hours, before a restart' => [[-7200], true, true],
            'hours, before a restart and two refreshes' => [[-7200, 0], true, true],
        ];
    }

    /**
     * When saving the newer rules failed, the cache still has the old ones, and they can say they are newer.
     *
     * @param list<int> $changes
     */
    #[DataProvider('clocksThatWereSetBack')]
    public function testReplacedRulesDoNotComeBackWhenTheClockWasSetBack(array $changes, bool $isFull, bool $restarts): void
    {
        $cache = new FaultyCache();
        $manager = $this->manager($cache);
        self::assertColor('1', $manager);

        if ($restarts === true) {
            $manager = $this->manager($cache);
        }

        if ($isFull === true) {
            $cache->failOn('set', 'delete');
        }

        foreach ($changes as $change) {
            Clock::setWallClock($change);
            Clock::advance(1);

            try {
                $manager->refreshRules();
                $this->assertFalse($isFull);
            } catch (\RuntimeException) {
                $this->assertTrue($isFull, 'a refresh says that the rules were not saved');
            }
        }

        $newest = (string) (count($changes) + 1);
        self::assertColor($newest, self::withCopies($manager));
        $this->api->fail();
        // By now the old ones don't say that they are from the future.
        Clock::advance(2 * self::HOUR);
        self::assertColor($newest, self::withCopies($manager));
    }

    /** The clocks of two servers that share a cache are never quite the same. */
    public function testAnEntryFromAClockThatIsALittleAheadCountsAsNew(): void
    {
        $cache = new InMemoryCache();
        self::store($cache, self::RULES_KEY, FakeApi::file('saved') + ['zenmanage_asked_at' => Clock::wall() + 5]);

        self::assertColor('saved', $this->manager($cache));
        $this->assertAsked(0);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function entriesThatAreNoRulesFile(): array
    {
        return [
            'nothing' => [''],
            'half a file' => ['{"version":"v1","flags":[{"ver'],
            'text' => ['"rules"'],
            'a number' => ['42'],
            'no flags' => ['{"version":"v1"}'],
            'flags that are no list' => ['{"flags":"none"}'],
            'binary' => ["\x00\xFF\xFE"],
        ];
    }

    #[DataProvider('entriesThatAreNoRulesFile')]
    public function testAnEntryThatIsNoRulesFileIsReplaced(string $entry): void
    {
        $cache = new InMemoryCache();
        $cache->set(self::RULES_KEY, $entry);
        self::assertColor('1', self::withCopies($this->manager($cache)));
        self::assertColor('1', self::withCopies($this->manager($cache)));
        $this->assertAsked(1);

        $cache = new InMemoryCache();
        $cache->set(self::RULES_KEY, $entry);
        $this->api->fail();
        self::assertColor('default', self::withCopies($this->manager($cache)));
        $this->assertAsked(2);
        $this->assertOneProblem('Failed to load rules', 'defaults');
    }
}
