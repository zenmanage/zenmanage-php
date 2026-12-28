<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration\RuleLoading;

use PHPUnit\Framework\Attributes\DataProvider;
use Zenmanage\Cache\CacheInterface;
use Zenmanage\Exception\EvaluationException;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Tests\Support\Clock;

/** A manager and every copy made from it share the rules, the wait after a failed load and the load error (ZEN-1760). */
final class SharedRulesTest extends RuleLoadingTestCase
{
    #[DataProvider('cachesOfOneProcess')]
    public function testOneLoadServesCopiesMadeBeforeAndAfterIt(CacheInterface $cache): void
    {
        $manager = $this->manager($cache);
        $early = self::withCopies($manager);

        self::assertColor('1', $early[1], 'a copy loads the rules');
        self::assertColor('1', [...$early, ...self::withCopies($manager), ...self::withCopies($early[3])]);
        $this->assertAsked(1);
    }

    public function testAReloadByOneOfThemServesAll(): void
    {
        $manager = $this->manager();
        $early = self::withCopies($manager);
        self::assertColor('1', $early);
        Clock::advance(self::HOUR + 1);

        self::assertColor('2', $early[2], 'a copy loads the rules again');
        self::assertColor('2', [...$early, ...self::withCopies($manager)]);
        $this->assertAsked(2);
    }

    public function testARefreshOfOneOfThemServesAll(): void
    {
        $manager = $this->manager();
        $early = self::withCopies($manager);
        self::assertColor('1', $early);

        $early[3]->refreshRules();
        self::assertColor('2', [...$early, ...self::withCopies($manager)], 'after a copy refreshed the rules');

        $manager->refreshRules();
        self::assertColor('3', [...$early, ...self::withCopies($manager)], 'after the manager refreshed the rules');
        $this->assertAsked(3);
    }

    public function testAFailedFirstLoadByOneOfThemMakesAllWait(): void
    {
        $this->api->fail();
        $manager = $this->manager();
        $early = self::withCopies($manager);

        self::assertColor('default', $early[1]);
        self::assertColor('default', [...$early, ...self::withCopies($manager)]);
        $this->assertAsked(1);
    }

    public function testAFailedReloadByOneOfThemMakesAllWaitWithTheOldRules(): void
    {
        $manager = $this->manager();
        $early = self::withCopies($manager);
        self::assertColor('1', $early);
        $this->api->fail();
        Clock::advance(self::HOUR + 1);

        self::assertColor('1', $early[2]);
        self::assertColor('1', [...$early, ...self::withCopies($manager)]);
        $this->assertAsked(2);
    }

    public function testTheyShareTheLoadErrorAndItsEnd(): void
    {
        $this->api->fail();
        $manager = $this->manager();
        $copies = self::withCopies($manager);
        self::assertColor('default', $copies[1]);

        foreach ([...$copies, ...self::withCopies($manager)] as $copy) {
            $this->assertSame($this->api->error, self::errorOfAMissingFlag($copy)->getPrevious());
        }

        $this->api->work();
        $copies[2]->refreshRules();

        foreach ([...$copies, ...self::withCopies($manager)] as $copy) {
            $this->assertNull(self::errorOfAMissingFlag($copy)->getPrevious());
        }
    }

    /** The identifiers of a rules file are digests made with its salt, so a copy must never use one without the other. */
    public function testTheyShareTheHashMarkerWithTheRules(): void
    {
        $manager = $this->manager();
        $copy = $manager->withContext(Context::single('user', 'user-1'));
        self::assertColor('1', [$manager, $copy]);

        foreach (['salt-a', 'salt-b'] as $salt) {
            $this->api->file = self::fileForUser1($salt);
            $manager->refreshRules();
            self::assertColor('for user-1', $copy, "a file with {$salt}");
            self::assertColor('for others', $manager->withContext(Context::single('user', 'user-2')), "a file with {$salt}");
        }
    }

    private static function errorOfAMissingFlag(\Zenmanage\Flags\FlagManager $manager): EvaluationException
    {
        try {
            $manager->single('missing');
        } catch (EvaluationException $error) {
            return $error;
        }

        self::fail('single() did not throw for a missing flag without a default.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function fileForUser1(string $salt): array
    {
        $rule = [
            'version' => 'rul_1',
            'position' => 1,
            'criteria' => [
                'selector' => 'context',
                'comparer' => 'equal',
                'values' => [['type' => 'user', 'identifier' => hash('sha256', "{$salt}:user-1")]],
            ],
            'value' => ['version' => 'val_2', 'value' => ['string' => 'for user-1']],
        ];
        $file = \Zenmanage\Tests\Support\FakeApi::file('for others', [$rule]);
        $file['identifier_hash'] = ['algorithm' => 'sha256', 'salt' => $salt];

        return $file;
    }
}
