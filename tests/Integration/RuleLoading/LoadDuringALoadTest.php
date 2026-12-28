<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration\RuleLoading;

use Fiber;
use Zenmanage\Exception\FetchRulesException;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Tests\Support\Clock;
use Zenmanage\Tests\Support\FaultyCache;

/** Evaluations that start while the rules are being loaded, by the logger or the cache, or in another fiber (ZEN-1760). */
final class LoadDuringALoadTest extends RuleLoadingTestCase
{
    /** @var list<string> what each evaluation during a load was served */
    private array $served = [];

    public function testALoggerThatEvaluatesAFlagGetsWhatThereIs(): void
    {
        $manager = $this->manager();
        $this->logger->during = fn () => $this->evaluate($manager);

        self::assertColor('1', $manager);
        $this->assertAsked(1);
        $this->assertSame('default', $this->served()[0]);

        Clock::advance(self::HOUR + 1);
        self::assertColor('2', $manager);
        $this->assertAsked(2);
        $this->assertSame('1', $this->served()[0]);

        $this->api->fail();
        Clock::advance(self::HOUR + 1);
        self::assertColor('2', self::withCopies($manager));
        $this->assertAsked(3);
        $this->assertSame(['2'], array_values(array_unique($this->served())));

        $this->assertRefreshFails($manager);
        $this->api->work();
        $manager->refreshRules();
        self::assertColor('5', self::withCopies($manager));
        $this->assertAsked(5);
    }

    public function testACacheThatEvaluatesAFlagGetsWhatThereIs(): void
    {
        $cache = new FaultyCache();
        $manager = $this->manager($cache);
        $cache->before = fn () => $this->evaluate($manager);

        self::assertColor('1', $manager);
        $this->assertAsked(1);
        $this->assertSame(['default', 'default', '1', '1'], $this->served(), 'at two reads, and at the read and the write after the load');

        // Also when it is read for rules of another process, during a wait without rules.
        $this->api->fail();
        $cache = new FaultyCache();
        $manager = $this->manager($cache);
        $cache->before = fn () => $this->evaluate($manager);
        self::assertColor('default', self::withCopies($manager));
        $this->assertAsked(2);
    }

    public function testARefreshByTheLoggerDuringALoadIsRefused(): void
    {
        $manager = $this->manager();
        $refused = 0;
        $this->logger->during = static function () use ($manager, &$refused): void {
            try {
                $manager->refreshRules();
            } catch (FetchRulesException) {
                $refused++;
            }
        };

        self::assertColor('1', $manager);
        $manager->refreshRules();
        self::assertColor('2', $manager);
        $this->assertAsked(2);
        $this->assertGreaterThan(0, $refused);
    }

    public function testAnotherFiberGetsTheOldRulesDuringAReload(): void
    {
        $manager = $this->manager();
        self::assertColor('1', $manager);
        Clock::advance(self::HOUR + 1);

        $reload = $this->startInAFiber($manager);
        self::assertColor('1', self::withCopies($manager));
        $this->assertSame('1', $this->startInAFiberToTheEnd($manager));
        $this->assertAsked(2);

        $reload->resume();
        $this->assertSame('2', $reload->getReturn());
        self::assertColor('2', self::withCopies($manager));
        $this->assertAsked(2);
    }

    public function testAnotherFiberLoadsByItselfWhenThereAreNoRules(): void
    {
        $manager = $this->manager();
        $first = $this->startInAFiber($manager);
        $second = $this->startInAFiber($manager);
        $this->assertAsked(2);

        // The one that asked last ends first, so its rules stay.
        $second->resume();
        $this->assertSame('2', $second->getReturn());
        $first->resume();
        $this->assertSame('2', $first->getReturn());
        self::assertColor('2', self::withCopies($manager));
        $this->assertAsked(2);
    }

    public function testAFailedLoadDoesNotUndoTheOneOfAnotherFiber(): void
    {
        $manager = $this->manager();
        $this->api->fail();
        $failing = $this->startInAFiber($manager);
        $this->api->work();
        $this->api->during = null;
        self::assertColor('2', $manager);

        $failing->resume();
        $this->assertSame('2', $failing->getReturn());
        Clock::advance(self::HOUR - 1);
        self::assertColor('2', self::withCopies($manager));
        $this->assertAsked(2);
        $this->assertOneProblem('Failed to load rules');
    }

    /** A fiber that nobody resumes must not keep the others from loading the rules. */
    public function testAFiberThatNeverEndsItsLoad(): void
    {
        $manager = $this->manager();
        self::assertColor('1', $manager);
        Clock::advance(self::HOUR + 1);
        $stuck = $this->startInAFiber($manager);
        $this->api->during = null;
        Clock::advance(29);
        self::assertColor('1', $manager);

        Clock::advance(2);
        self::assertColor('3', $manager);
        $this->assertTrue($stuck->isSuspended());
    }

    /** A request that is abandoned must not leave the rules marked as being loaded. */
    public function testAFiberThatIsDestroyedDuringALoad(): void
    {
        $manager = $this->manager();
        self::assertColor('1', $manager);
        Clock::advance(self::HOUR + 1);
        $abandoned = $this->startInAFiber($manager);
        unset($abandoned);
        gc_collect_cycles();
        $this->api->during = null;

        // Also in a fiber that gets the number of the one that is gone.
        for ($number = 0; $number < 3; $number++) {
            Clock::advance(31);
            $this->assertSame('3', $this->startInAFiberToTheEnd($manager));
        }
    }

    /** In a Swoole coroutine there is no Fiber, so it is known by its number. */
    public function testAnotherSwooleCoroutineLoadsByItselfWhenThereAreNoRules(): void
    {
        if (extension_loaded('swoole') === true) {
            $this->markTestSkipped('This test brings its own coroutine class.');
        }

        class_exists('Swoole\Coroutine', false) || class_alias(FakeCoroutine::class, 'Swoole\Coroutine');
        $manager = $this->manager();
        $this->api->during = function () use ($manager): void {
            if ($this->api->asked === 1) {
                self::assertColor('default', $manager, 'the same coroutine');
                FakeCoroutine::$current = 2;
                self::assertColor('2', $manager, 'another coroutine');
                FakeCoroutine::$current = 1;
            }
        };

        try {
            FakeCoroutine::$current = 1;
            self::assertColor('2', $manager);
            $this->assertAsked(2);
        } finally {
            FakeCoroutine::$current = -1;
        }
    }

    /**
     * What evaluations during a load were served since the last time.
     *
     * @return non-empty-list<string>
     */
    private function served(): array
    {
        $served = $this->served;
        $this->served = [];

        if ($served === []) {
            $this->fail('Nothing was evaluated during a load.');
        }

        return $served;
    }

    private function evaluate(FlagManager $manager): void
    {
        $this->served[] = $manager->single('color', 'default')->asString();
        $manager->all();
    }

    private function startInAFiberToTheEnd(FlagManager $manager): mixed
    {
        $fiber = new Fiber(static fn (): string => $manager->single('color', 'default')->asString());
        $fiber->start();

        return $fiber->getReturn();
    }

    /**
     * An evaluation in a fiber, stopped in the middle of its load.
     *
     * @return Fiber<mixed, mixed, mixed, mixed>
     */
    private function startInAFiber(FlagManager $manager): Fiber
    {
        $this->api->during = static function (): void {
            if (Fiber::getCurrent() !== null) {
                Fiber::suspend();
            }
        };
        $fiber = new Fiber(static fn (): string => $manager->single('color', 'default')->asString());
        $fiber->start();
        $this->assertTrue($fiber->isSuspended());

        return $fiber;
    }
}
