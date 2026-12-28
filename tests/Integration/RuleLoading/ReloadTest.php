<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration\RuleLoading;

use PHPUnit\Framework\Attributes\DataProvider;
use Zenmanage\Cache\CacheInterface;
use Zenmanage\Cache\InMemoryCache;
use Zenmanage\Tests\Support\Clock;
use Zenmanage\Tests\Support\FaultyCache;

/** The rules are loaded again after the cache TTL, and what a failed reload or refresh leaves behind (ZEN-1760). */
final class ReloadTest extends RuleLoadingTestCase
{
    #[DataProvider('cachesOfOneProcess')]
    public function testTheRulesAreLoadedAgainAfterTheTtl(CacheInterface $cache): void
    {
        $manager = $this->manager($cache);
        self::assertColor('1', $manager);

        Clock::advance(self::HOUR - 1);
        self::assertColor('1', self::withCopies($manager));
        $this->assertAsked(1);

        Clock::advance(2);
        self::assertColor('2', self::withCopies($manager));
        Clock::advance(self::HOUR - 1);
        self::assertColor('2', self::withCopies($manager));
        Clock::advance(2);
        self::assertColor('3', self::withCopies($manager));
        $this->assertAsked(3);
    }

    public function testTheClockOfTheWallDoesNotDecideInOneProcess(): void
    {
        $manager = $this->manager();
        self::assertColor('1', $manager);

        Clock::setWallClock(30 * self::DAY);
        self::assertColor('1', $manager);
        Clock::setWallClock(-60 * self::DAY);
        self::assertColor('1', $manager);

        Clock::advance(self::HOUR + 1);
        self::assertColor('2', $manager, 'although these rules look older than the ones before');
        $manager->refreshRules();
        self::assertColor('3', $manager);
    }

    #[DataProvider('cachesOfOneProcess')]
    public function testAFailedReloadKeepsTheOldRules(CacheInterface $cache): void
    {
        $manager = $this->manager($cache);
        self::assertColor('1', $manager);
        $this->api->fail();
        Clock::advance(self::HOUR + 1);

        for ($failed = 1; $failed <= 3; $failed++) {
            self::assertColor('1', self::withCopies($manager));
            $this->assertAsked(1 + $failed);
            Clock::advance(31);
        }

        $this->api->work();
        self::assertColor('5', self::withCopies($manager));
        Clock::advance(self::HOUR - 1);
        self::assertColor('5', self::withCopies($manager));
    }

    #[DataProvider('cachesOfOneProcess')]
    public function testAFailedRefreshThrowsKeepsTheRulesAndStartsTheWait(CacheInterface $cache): void
    {
        $manager = $this->manager($cache);
        self::assertColor('1', $manager);
        $this->api->fail();
        $this->assertRefreshFails($manager);
        self::assertColor('1', self::withCopies($manager));

        $this->api->work();
        Clock::advance(29);
        self::assertColor('1', self::withCopies($manager));
        $this->assertAsked(2);

        // The rules are far from their TTL, and the cache still has them. The API is asked all the same.
        Clock::advance(2);
        self::assertColor('3', self::withCopies($manager));
    }

    public function testAFailedRefreshDuringTheWaitStartsItAgain(): void
    {
        $this->api->fail();
        $cache = new InMemoryCache();
        $manager = $this->manager($cache);
        self::assertColor('default', $manager);
        Clock::advance(20);
        $this->assertRefreshFails($manager);

        Clock::advance(29);
        self::assertColor('default', [$manager, $this->manager($cache)]);
        $this->assertAsked(2);
        Clock::advance(2);
        self::assertColor('default', $manager);
        $this->assertAsked(3);
    }

    /** As Laravel's webhook does: the request that refreshes the rules is not the one that uses them. */
    #[DataProvider('lastingCaches')]
    public function testAFailedRefreshInOneRequestHoldsForTheNext(string $backend): void
    {
        $open = $this->lastingCache($backend);
        self::assertColor('1', $this->manager($open()));
        Clock::advance(60);
        $this->api->fail();
        $this->assertRefreshFails($this->manager($open()));

        // During the wait, the old rules.
        $this->api->work();
        Clock::advance(29);
        $during = $this->manager($open());
        self::assertColor('1', self::withCopies($during));
        $this->assertAsked(2);

        // After it, the API is asked although the saved rules are younger than the TTL.
        Clock::advance(2);
        self::assertColor('3', self::withCopies($this->manager($open())), 'the next request');
        self::assertColor('3', self::withCopies($during), 'the request that began during the wait');
        self::assertColor('3', self::withCopies($this->manager($open())), 'the request after that');
        $this->assertAsked(3);
    }

    /** That the refresh failed is known until a load works, however many loads fail in between. */
    #[DataProvider('lastingCaches')]
    public function testAFailedRefreshIsNotForgottenWhenTheNextLoadsFailToo(string $backend): void
    {
        $open = $this->lastingCache($backend);
        $running = $this->manager($open());
        self::assertColor('1', $running);
        $this->api->fail();
        $this->assertRefreshFails($running);

        for ($failed = 1; $failed <= 3; $failed++) {
            Clock::advance(31);
            self::assertColor('1', self::withCopies($this->manager($open())));
            $this->assertAsked(2 + $failed);
        }

        $this->api->work();
        Clock::advance(31);
        self::assertColor('6', $this->manager($open()));
        self::assertColor('6', $running);
        $this->assertAsked(6);
    }

    /** Rules that were asked for after the refresh that failed are not the ones it was to replace. */
    public function testNewerRulesFromAnotherProcessEndAFailedRefresh(): void
    {
        $cache = new InMemoryCache();
        $running = $this->manager($cache);
        self::assertColor('1', $running);
        $this->api->fail();
        $this->assertRefreshFails($running);
        $this->api->work();
        Clock::advance(1);
        $this->manager($cache)->refreshRules();

        self::assertColor('3', $this->manager($cache), 'a new request, during the wait');
        Clock::advance(31);
        self::assertColor('3', $running, 'the process whose refresh failed, after its wait');
        $this->assertAsked(3);
    }

    /** The clock can be set back between a failed refresh and the load that works. */
    public function testAFailedRefreshIsOverAfterALoadThatWorkedAlthoughTheClockWasSetBack(): void
    {
        $cache = new InMemoryCache();
        self::assertColor('1', $this->manager($cache));
        $this->api->fail();
        $this->assertRefreshFails($this->manager($cache));
        $this->api->work();
        Clock::setWallClock(-2 * self::HOUR);
        self::assertColor('3', $this->manager($cache));

        for ($minute = 0; $minute < 59; $minute++) {
            Clock::advance(60);
            self::assertColor('3', $this->manager($cache));
        }

        $this->assertAsked(3);
    }

    public function testAnEvaluationWithRulesNeverReadsTheCache(): void
    {
        $cache = new FaultyCache();
        $manager = $this->manager($cache);
        self::assertColor('1', $manager);
        $cache->calls = [];

        self::assertColor('1', self::withCopies($manager));
        $manager->all();
        $this->assertSame([], $cache->calls);

        // Nor during a wait.
        $this->api->fail();
        $this->assertRefreshFails($manager);
        $cache->calls = [];
        self::assertColor('1', self::withCopies($manager));
        $manager->all();
        $this->assertSame([], $cache->calls);
    }

    public function testTheFirstEvaluationOfARequestReadsTheCacheTwice(): void
    {
        $cache = new FaultyCache();
        self::assertColor('1', $this->manager($cache));
        $cache->calls = [];

        self::assertColor('1', self::withCopies($this->manager($cache)));
        $this->assertSame(['get ' . self::WAIT_KEY, 'get ' . self::RULES_KEY], $cache->calls);
    }

    /** Without a TTL the rules of a process stay until refreshRules(), and a new one asks the API first. */
    #[DataProvider('lastingCaches')]
    public function testATtlOf0(string $backend): void
    {
        $open = $this->lastingCache($backend);
        $running = $this->manager($open(), 0);
        self::assertColor('1', $running);
        Clock::advance(30 * self::DAY - 60);
        self::assertColor('1', self::withCopies($running), 'a process that has rules');

        self::assertColor('2', self::withCopies($this->manager($open(), 0)), 'a new request');
        self::assertColor('3', self::withCopies($this->manager($open(), 0)), 'the request right after it');
        self::assertColor('1', $running);
        $this->assertAsked(3);

        // In an outage, a new request uses what was saved, and the others wait.
        $this->api->fail();
        self::assertColor('3', self::withCopies($this->manager($open(), 0)));
        $this->assertOneProblem('old rules');
        self::assertColor('3', self::withCopies($this->manager($open(), 0)));
        Clock::advance(29);
        self::assertColor('3', self::withCopies($this->manager($open(), 0)));
        $this->assertAsked(4);
        Clock::advance(2);
        self::assertColor('3', self::withCopies($this->manager($open(), 0)));
        $this->assertAsked(5);

        // A failed refresh is tried again after the wait, also in a process whose rules never expire.
        $this->assertRefreshFails($running);
        $this->api->work();
        Clock::advance(31);
        self::assertColor('7', $running);
    }
}
