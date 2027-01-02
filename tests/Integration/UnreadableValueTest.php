<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration;

use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Zenmanage\Api\ApiClientInterface;
use Zenmanage\Api\Response\RulesResponse;
use Zenmanage\Cache\InMemoryCache;
use Zenmanage\Exception\EvaluationException;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Flags\DefaultsCollection;
use Zenmanage\Flags\Flag;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Rules\RuleEngine;

/**
 * ZEN-2726: a flag of a known type whose chosen value this release can't read is missing. The value is checked after
 * the rollout and the rules have chosen it: single() serves the default and all() leaves the flag out for a context
 * that is served such a value, and every other context is served as before. Every case runs from a downloaded file,
 * from a cached one, and from a file that went through the cache first.
 */
final class UnreadableValueTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return ['downloaded' => ['download'], 'cached' => ['cache'], 'round trip' => ['roundtrip']];
    }

    /**
     * What a string flag can't read: a wrapper it doesn't know, a value of another type, and a payload of the wrong
     * shape under its own key.
     *
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function unreadableWrappers(): array
    {
        $wrappers = [
            'unknown wrapper' => ['duration' => 'PT5S'],
            'another type' => ['boolean' => true],
            'a number' => ['number' => 1],
            'an object under string' => ['string' => ['a' => 1]],
            'a boolean under string' => ['string' => true],
            'null under string' => ['string' => null],
        ];
        $cases = [];

        foreach (self::sources() as $source => [$name]) {
            foreach ($wrappers as $label => $wrapper) {
                $cases["{$source}: {$label}"] = [$name, $wrapper];
            }
        }

        return $cases;
    }

    /**
     * @param array<string, mixed> $wrapper
     */
    #[DataProvider('unreadableWrappers')]
    public function testAnUnreadableBaseValueIsMissing(string $source, array $wrapper): void
    {
        $odd = $this->stringFlag('odd', 'unused');
        $odd['target'] = $this->target($wrapper);

        $manager = $this->manager($source, [$odd, $this->stringFlag('healthy', 'on')])->withContext(Context::single('user', 'bob'));

        $this->assertSame('unset', $manager->single('odd', 'unset')->asString());
        $this->assertSame('on', $manager->single('healthy')->asString());
        $this->assertSame(['healthy'], $this->keys($manager));

        $defaults = $manager->withDefaults(DefaultsCollection::fromArray(['odd' => 'collected']));
        $this->assertSame('collected', $defaults->single('odd')->asString());

        $this->expectException(EvaluationException::class);
        $manager->single('odd');
    }

    /**
     * @param array<string, mixed> $wrapper
     */
    #[DataProvider('unreadableWrappers')]
    public function testAnUnreadableValueOfAMatchingRuleIsMissingWithoutFallingThrough(string $source, array $wrapper): void
    {
        $odd = $this->stringFlag('odd', 'base');
        $odd['rules'] = [
            $this->rule(1, 'alice', $wrapper),
            $this->rule(2, 'alice', ['string' => 'second']),
        ];

        $manager = $this->manager($source, [$odd]);
        $alice = $manager->withContext(Context::single('user', 'alice'));
        $bob = $manager->withContext(Context::single('user', 'bob'));

        // The context that matches the rule is served neither the rule after it nor the base value.
        $this->assertSame('unset', $alice->single('odd', 'unset')->asString());
        $this->assertSame([], $this->keys($alice));
        // Every other context is served as before.
        $this->assertSame('base', $bob->single('odd', 'unset')->asString());
        $this->assertSame(['odd'], $this->keys($bob));
    }

    /**
     * @param array<string, mixed> $wrapper
     */
    #[DataProvider('unreadableWrappers')]
    public function testAnUnreadableRolloutValueIsMissingInsideTheRolloutOnly(string $source, array $wrapper): void
    {
        $inside = $this->rolloutFlag(100, $wrapper);
        $outside = $this->rolloutFlag(0, $wrapper);
        $alice = Context::single('user', 'alice');

        $this->assertSame('unset', $this->manager($source, [$inside])->withContext($alice)->single('odd', 'unset')->asString());
        $this->assertSame([], $this->keys($this->manager($source, [$inside])->withContext($alice)));
        $this->assertSame('base', $this->manager($source, [$outside])->withContext($alice)->single('odd', 'unset')->asString());
        $this->assertSame(['odd'], $this->keys($this->manager($source, [$outside])->withContext($alice)));
    }

    #[DataProvider('sources')]
    public function testAnUnreadableValueOfARolloutRuleIsMissingForTheContextThatMatchesIt(string $source): void
    {
        $flag = $this->rolloutFlag(100, ['string' => 'rolled-out'], [$this->rule(1, 'alice', ['duration' => 'PT5S'])]);

        $manager = $this->manager($source, [$flag]);

        $this->assertSame('unset', $manager->withContext(Context::single('user', 'alice'))->single('odd', 'unset')->asString());
        $this->assertSame('rolled-out', $manager->withContext(Context::single('user', 'bob'))->single('odd', 'unset')->asString());
    }

    #[DataProvider('sources')]
    public function testAReadableRuleIsServedOverAnUnreadableBaseValue(string $source): void
    {
        $odd = $this->stringFlag('odd', 'unused');
        $odd['target'] = $this->target(['duration' => 'PT5S']);
        $odd['rules'] = [$this->rule(1, 'alice', ['string' => 'ruled'])];

        $manager = $this->manager($source, [$odd]);

        $this->assertSame('ruled', $manager->withContext(Context::single('user', 'alice'))->single('odd', 'unset')->asString());
        $this->assertSame('unset', $manager->withContext(Context::single('user', 'bob'))->single('odd', 'unset')->asString());
    }

    #[DataProvider('sources')]
    public function testAReadableRolloutIsServedOverAnUnreadableBaseValue(string $source): void
    {
        $odd = $this->rolloutFlag(100, ['string' => 'rolled-out']);
        $odd['target'] = $this->target(['duration' => 'PT5S']);

        $manager = $this->manager($source, [$odd]);

        $this->assertSame('rolled-out', $manager->withContext(Context::single('user', 'alice'))->single('odd', 'unset')->asString());
        // Without an identifier a context is never inside the rollout.
        $this->assertSame('unset', $manager->single('odd', 'unset')->asString());
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function valuesWithNothingInThem(): array
    {
        $cases = [];

        foreach (self::sources() as $source => [$name]) {
            $cases["{$source}: no value"] = [$name, ['version' => 'val_2']];
            $cases["{$source}: empty wrapper"] = [$name, ['version' => 'val_2', 'value' => []]];
        }

        return $cases;
    }

    /**
     * @param array<string, mixed> $value
     */
    #[DataProvider('valuesWithNothingInThem')]
    public function testARuleWithNothingInItsValueIsSkipped(string $source, array $value): void
    {
        $odd = $this->stringFlag('odd', 'base');
        $rule = $this->rule(1, 'alice', ['string' => 'unused']);
        $rule['value'] = $value;
        $odd['rules'] = [$rule, $this->rule(2, 'alice', ['string' => 'second'])];

        $manager = $this->manager($source, [$odd])->withContext(Context::single('user', 'alice'));

        $this->assertSame('second', $manager->single('odd', 'unset')->asString());
    }

    #[DataProvider('sources')]
    public function testAValueIsCheckedAgainstTheTypeOfTheFlag(string $source): void
    {
        $flags = [];

        foreach ([['boolean', ['string' => 'yes']], ['number', ['string' => '1']], ['json', ['string' => 'x']], ['json', ['json' => 5]]] as $i => [$type, $wrapper]) {
            $flag = $this->stringFlag("odd{$i}", 'unused');
            $flag['type'] = $type;
            $flag['target'] = $this->target($wrapper);
            $flags[] = $flag;
        }

        $manager = $this->manager($source, [...$flags, $this->stringFlag('healthy', 'on')]);

        $this->assertSame(['healthy'], $this->keys($manager));
    }

    #[DataProvider('sources')]
    public function testAFalsyValueOfTheRightTypeIsStillServed(string $source): void
    {
        $flags = [];

        foreach ([['boolean', ['boolean' => false]], ['number', ['number' => 0]], ['string', ['string' => '']], ['json', ['json' => []]]] as $i => [$type, $wrapper]) {
            $flag = $this->stringFlag("falsy{$i}", 'unused');
            $flag['type'] = $type;
            $flag['target'] = $this->target($wrapper);
            $flags[] = $flag;
        }

        $this->assertSame(['falsy0', 'falsy1', 'falsy2', 'falsy3'], $this->keys($this->manager($source, $flags)));
    }

    public function testAnUnreadableValueIsLoggedAtDebugLevelWithTheFlagKey(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<array{string, array<array-key, mixed>}> */
            public array $debug = [];

            /**
             * @param array<array-key, mixed> $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'debug') {
                    $this->debug[] = [(string) $message, $context];
                }
            }
        };
        $odd = $this->stringFlag('odd', 'unused');
        $odd['target'] = $this->target(['duration' => 'PT5S']);
        $manager = $this->manager('cache', [$odd], $logger)->withContext(Context::single('user', 'bob'));

        $manager->single('odd', 'unset');

        $messages = array_filter($logger->debug, static fn (array $entry): bool => ($entry[1]['key'] ?? null) === 'odd');
        $this->assertCount(1, $messages);
    }

    /**
     * @param list<array<string, mixed>> $flags
     */
    private function manager(string $source, array $flags, ?AbstractLogger $logger = null): FlagManager
    {
        $file = ['version' => '2026-02-24', 'flags' => $flags];
        $cache = new InMemoryCache();
        /** @var \Mockery\MockInterface&ApiClientInterface $apiClient */
        $apiClient = Mockery::mock(ApiClientInterface::class);
        /** @var \Mockery\Expectation $report */
        $report = $apiClient->shouldReceive('reportUsage');
        $report->andReturnNull();

        if ($source === 'cache') {
            $cache->set('zenmanage_php_rules_v1', json_encode($file, JSON_THROW_ON_ERROR), 3600);
            $apiClient->shouldNotReceive('getRules');
        } else {
            /** @var \Mockery\Expectation $rules */
            $rules = $apiClient->shouldReceive('getRules');
            $rules->andReturn(RulesResponse::fromArray($file));
        }

        $manager = $logger === null
            ? new FlagManager($apiClient, $cache, new RuleEngine(), 3600)
            : new FlagManager($apiClient, $cache, new RuleEngine(), 3600, $logger);

        if ($source === 'roundtrip') {
            // The first manager downloads the file and writes it to the cache; the one returned reads it back.
            $manager->all();
            /** @var \Mockery\MockInterface&ApiClientInterface $cachedOnly */
            $cachedOnly = Mockery::mock(ApiClientInterface::class);
            /** @var \Mockery\Expectation $cachedReport */
            $cachedReport = $cachedOnly->shouldReceive('reportUsage');
            $cachedReport->andReturnNull();
            $cachedOnly->shouldNotReceive('getRules');

            return new FlagManager($cachedOnly, $cache, new RuleEngine(), 3600);
        }

        return $manager;
    }

    /**
     * @return list<string>
     */
    private function keys(FlagManager $manager): array
    {
        return array_values(array_map(static fn (Flag $flag): string => $flag->getKey(), $manager->all()));
    }

    /**
     * @return array<string, mixed>
     */
    private function stringFlag(string $key, string $value): array
    {
        return [
            'version' => 'fla_1',
            'type' => 'string',
            'key' => $key,
            'name' => $key,
            'target' => $this->target(['string' => $value]),
            'rules' => [],
        ];
    }

    /**
     * @param array<string, mixed>       $wrapper
     * @param list<array<string, mixed>> $rules
     *
     * @return array<string, mixed>
     */
    private function rolloutFlag(int $percentage, array $wrapper, array $rules = []): array
    {
        $flag = $this->stringFlag('odd', 'base');
        $flag['rollout'] = [
            'target' => $this->target($wrapper),
            'rules' => $rules,
            'percentage' => $percentage,
            'salt' => 'salt',
            'status' => 'active',
        ];

        return $flag;
    }

    /**
     * @param array<string, mixed> $wrapper
     *
     * @return array<string, mixed>
     */
    private function target(array $wrapper): array
    {
        return ['version' => 'tar_1', 'value' => ['version' => 'val_1', 'value' => $wrapper]];
    }

    /**
     * @param array<string, mixed> $wrapper
     *
     * @return array<string, mixed>
     */
    private function rule(int $position, string $identifier, array $wrapper): array
    {
        return [
            'version' => "rul_{$position}",
            'position' => $position,
            'criteria' => [
                'selector' => 'context',
                'selector_subtype' => null,
                'comparer' => 'equal',
                'values' => [['identifier' => $identifier, 'type' => 'user']],
            ],
            'value' => ['version' => 'val_2', 'value' => $wrapper],
        ];
    }
}
