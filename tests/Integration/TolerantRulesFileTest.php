<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration;

use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
 * ZEN-2588, ZEN-2589, ZEN-2590: a rules file this release doesn't fully understand costs at most the part it can't
 * read. Every case runs twice, once from a downloaded file and once from the cached one.
 */
final class TolerantRulesFileTest extends TestCase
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
        return ['downloaded' => ['download'], 'cached' => ['cache']];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unknownComparers(): array
    {
        $cases = [];

        foreach (['download', 'cache'] as $source) {
            foreach (['sounds_like', 'not_sounds_like', 'notsoundslike', ''] as $comparer) {
                $cases["{$source} '{$comparer}'"] = [$source, $comparer];
            }
        }

        return $cases;
    }

    #[DataProvider('unknownComparers')]
    public function testARuleWithAnUnknownComparerIsSkippedAndLaterRulesStillApply(string $source, string $comparer): void
    {
        $flag = $this->stringFlag('mode', 'fallback');
        $flag['rules'] = [
            $this->rule(1, 'attribute', 'country', $comparer, ['US'], 'unknown-comparer'),
            $this->rule(2, 'attribute', 'country', $comparer, [], 'unknown-comparer-without-values'),
            $this->rule(3, 'context', null, $comparer, [['identifier' => 'user-1', 'type' => 'user']], 'unknown-context'),
            $this->rule(4, 'segment', null, $comparer, [['identifier' => 'user-1', 'type' => 'user']], 'unknown-segment'),
            $this->rule(5, 'attribute', 'country', 'equal', ['US'], 'second'),
        ];

        $manager = $this->manager($source, [$flag])
            ->withContext(Context::fromArray([
                'type' => 'user',
                'identifier' => 'user-1',
                'attributes' => [['key' => 'country', 'values' => [['value' => 'US']]]],
            ]));

        $this->assertSame('second', $manager->single('mode')->asString());
        $this->assertSame('second', $manager->all()[0]->asString());
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function unusableFlags(): array
    {
        $changes = [
            'no target' => ['target' => null],
            'empty target' => ['target' => []],
            'target without a value' => ['target' => ['version' => 'tar_1', 'value' => []]],
            'no type' => ['type' => null],
        ];
        $cases = [];

        foreach (['download', 'cache'] as $source) {
            foreach ($changes as $name => $change) {
                $cases["{$source}: {$name}"] = [$source, $change];
            }
        }

        return $cases;
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('unusableFlags')]
    public function testAFlagWithNoUsableValueIsTreatedAsMissing(string $source, array $change): void
    {
        $broken = $this->stringFlag('broken', 'served');

        foreach ($change as $key => $value) {
            if ($value === null) {
                unset($broken[$key]);
            } else {
                $broken[$key] = $value;
            }
        }

        $manager = $this->manager($source, [$broken, $this->stringFlag('healthy', 'on')]);

        $this->assertSame('unset', $manager->single('broken', 'unset')->asString());
        $this->assertSame('on', $manager->single('healthy')->asString());
        $this->assertSame(['healthy'], array_map(static fn (Flag $flag): string => $flag->getKey(), $manager->all()));

        $defaults = $manager->withDefaults(DefaultsCollection::fromArray(['broken' => 'collected']));
        $this->assertSame('collected', $defaults->single('broken')->asString());

        $this->expectException(EvaluationException::class);
        $manager->single('broken');
    }

    #[DataProvider('sources')]
    public function testARolloutStillServesAFlagThatHasNoPublishedValueBesideIt(string $source): void
    {
        $flag = $this->stringFlag('mode', 'unused');
        $flag['target'] = [];
        $flag['rollout'] = [
            'target' => $this->target('rolled-out'),
            'rules' => [],
            'percentage' => 100,
            'salt' => 'salt',
            'status' => 'active',
        ];

        $manager = $this->manager($source, [$flag]);
        $identified = $manager->withContext(Context::single('user', 'user-1'));

        $this->assertSame('rolled-out', $identified->single('mode', 'unset')->asString());
        // Outside the rollout there is no value, so the flag is missing.
        $this->assertSame('unset', $manager->single('mode', 'unset')->asString());
        $this->assertSame([], $manager->all());
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public static function percentages(): array
    {
        return [
            'downloaded, above 100' => ['download', 150, 'rolled-out'],
            'cached, above 100' => ['cache', 150, 'rolled-out'],
            'downloaded, below 0' => ['download', -50, 'base'],
            'cached, below 0' => ['cache', -50, 'base'],
        ];
    }

    #[DataProvider('percentages')]
    public function testARolloutPercentageOutsideZeroToOneHundredIsClamped(string $source, int $percentage, string $expected): void
    {
        $flag = $this->stringFlag('mode', 'base');
        $flag['rollout'] = [
            'target' => $this->target('rolled-out'),
            'rules' => [],
            'percentage' => $percentage,
            'salt' => 'salt',
            'status' => 'active',
        ];

        $manager = $this->manager($source, [$flag])->withContext(Context::single('user', 'user-1'));

        $this->assertSame($expected, $manager->single('mode')->asString());
        $this->assertSame($expected, $manager->all()[0]->asString());
    }

    /**
     * @param list<array<string, mixed>> $flags
     */
    private function manager(string $source, array $flags): FlagManager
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

        return new FlagManager($apiClient, $cache, new RuleEngine(), 3600);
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
            'target' => $this->target($value),
            'rules' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function target(string $value): array
    {
        return ['version' => 'tar_1', 'value' => ['version' => 'val_1', 'value' => ['string' => $value]]];
    }

    /**
     * @param list<mixed> $values
     *
     * @return array<string, mixed>
     */
    private function rule(int $position, string $selector, ?string $subtype, string $comparer, array $values, string $result): array
    {
        return [
            'version' => "rul_{$position}",
            'position' => $position,
            'criteria' => [
                'selector' => $selector,
                'selector_subtype' => $subtype,
                'comparer' => $comparer,
                'values' => $values,
            ],
            'value' => ['version' => 'val_2', 'value' => ['string' => $result]],
        ];
    }
}
