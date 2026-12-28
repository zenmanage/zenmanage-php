<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration\RuleLoading;

use PHPUnit\Framework\Attributes\DataProvider;
use Zenmanage\Cache\InMemoryCache;
use Zenmanage\Tests\Support\Clock;

/** Each failed load logs one warning: that it failed, why, and what is served instead (ZEN-1760). */
final class WarningTest extends RuleLoadingTestCase
{
    #[DataProvider('lastingCaches')]
    public function testAFailedFirstLoad(string $backend): void
    {
        $this->api->fail();
        $open = $this->lastingCache($backend);
        $manager = $this->manager($open());

        for ($call = 0; $call < 3; $call++) {
            self::assertColor('default', self::withCopies($manager));
            $manager->all();
        }

        $this->assertOneProblem('Failed to load rules', 'defaults', 'after 3 attempts', '500 Internal Server Error');

        self::assertColor('default', self::withCopies($this->manager($open())));
        $this->manager($open())->all();
        $this->assertNoProblem('in later requests');
    }

    #[DataProvider('lastingCaches')]
    public function testAFailedReload(string $backend): void
    {
        $open = $this->lastingCache($backend);
        $manager = $this->manager($open());
        self::assertColor('1', $manager);
        $this->api->fail();
        Clock::advance(self::HOUR + 1);

        for ($call = 0; $call < 3; $call++) {
            self::assertColor('1', self::withCopies($manager));
            $manager->all();
        }

        $this->assertOneProblem('Failed to load rules', 'old rules', 'after 3 attempts', '500 Internal Server Error');

        self::assertColor('1', self::withCopies($this->manager($open())));
        $this->manager($open())->all();
        $this->assertNoProblem('in later requests');
    }

    public function testAFailedRefresh(): void
    {
        $cache = new InMemoryCache();
        $this->api->fail();
        $manager = $this->manager($cache);
        $this->assertRefreshFails($manager);
        $this->assertOneProblem('Failed to load rules', 'defaults', 'after 3 attempts');
        self::assertColor('default', self::withCopies($manager));
        $this->assertNoProblem();

        $this->api->work();
        $manager->refreshRules();
        $this->api->fail();
        $this->assertRefreshFails($manager);
        $this->assertOneProblem('Failed to load rules', 'old rules', 'after 3 attempts');
        self::assertColor('2', [...self::withCopies($manager), $this->manager($cache)]);
        $this->assertNoProblem();
    }

    public function testEachFailedLoadLogsOne(): void
    {
        $this->api->fail();
        $cache = new InMemoryCache();
        $manager = $this->manager($cache);

        for ($failed = 1; $failed <= 3; $failed++) {
            self::assertColor('default', [...self::withCopies($manager), $this->manager($cache)]);
            $this->assertOneProblem('defaults');
            Clock::advance(31);
        }

        $this->api->work();
        self::assertColor('4', [...self::withCopies($manager), $this->manager($cache)]);
        $this->assertNoProblem();
    }

    public function testALoggerThatThrowsChangesNothing(): void
    {
        $this->logger->during = static function (): never {
            throw new \RuntimeException('the disk with the log is full');
        };
        $cache = new InMemoryCache();
        $manager = $this->manager($cache);
        self::assertColor('1', $manager);

        $this->api->fail();
        Clock::advance(self::HOUR + 1);
        self::assertColor('1', [...self::withCopies($manager), $this->manager($cache)]);
        $this->assertRefreshFails($manager);
        $this->assertAsked(3);
    }
}
