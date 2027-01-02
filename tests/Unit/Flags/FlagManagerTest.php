<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Flags;

use Mockery;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Zenmanage\Api\ApiClientInterface;
use Zenmanage\Api\Response\RulesResponse;
use Zenmanage\Cache\CacheInterface;
use Zenmanage\Exception\EvaluationException;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Flags\DefaultsCollection;
use Zenmanage\Flags\Flag;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Rules\RuleEngineInterface;

final class FlagManagerTest extends TestCase
{
    private \Mockery\MockInterface $apiClient;

    private \Mockery\MockInterface $cache;

    private \Mockery\MockInterface $ruleEngine;

    protected function setUp(): void
    {
        $this->apiClient = Mockery::mock(ApiClientInterface::class);
        $this->cache = Mockery::mock(CacheInterface::class);
        $this->ruleEngine = Mockery::mock(RuleEngineInterface::class);
    }

    protected function tearDown(): void
    {
        Mockery::close();
    }

    /**
     * @return array<string, mixed>
     */
    private function loadFixture(): array
    {
        $contents = file_get_contents(__DIR__ . '/../../Fixtures/rules.json') ?: '';

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($contents, true) ?? [];

        return $decoded;
    }

    private function fixtureResponse(): RulesResponse
    {
        return RulesResponse::fromArray($this->loadFixture());
    }

    private function fixtureResponseWithBoolean(bool $value): RulesResponse
    {
        $data = $this->loadFixture();

        /** @var array<int, array<string, mixed>> $flags */
        $flags = $data['flags'];
        /** @var array<string, mixed> $flag */
        $flag = $flags[0];
        /** @var array<string, mixed> $target */
        $target = $flag['target'];
        /** @var array<string, mixed> $targetValue */
        $targetValue = $target['value'];
        /** @var array<string, mixed> $innerValue */
        $innerValue = $targetValue['value'];

        $innerValue['boolean'] = $value;
        $targetValue['value'] = $innerValue;
        $target['value'] = $targetValue;
        $flag['target'] = $target;
        $flags[0] = $flag;
        $data['flags'] = $flags;

        return RulesResponse::fromArray($data);
    }

    /**
     * @return \Mockery\Expectation
     */
    private function expectOnce(Mockery\MockInterface $mock, string $method)
    {
        /** @var \Mockery\Expectation $expectation */
        $expectation = $mock->shouldReceive($method);

        return $expectation->once();
    }

    /**
     * The rules in the cache are read once. No earlier load failed, so there is no wait beside them.
     */
    private function expectCacheRead(string|false|null $rules): void
    {
        $this->expectOnce($this->cache, 'get')->with('zenmanage_php_rules_v1')->andReturn($rules);
        $this->expectOnce($this->cache, 'get')->with('zenmanage_php_rules_wait_v1')->andReturnNull();
    }

    /**
     * The API has answered. The rules are saved, unless the cache has newer ones by then.
     */
    private function expectSavedRules(): void
    {
        $this->expectOnce($this->cache, 'get')->with('zenmanage_php_rules_v1')->andReturnNull();
        $this->expectOnce($this->cache, 'set')->with('zenmanage_php_rules_v1', Mockery::type('string'), 3600 + 30 * 24 * 3600);
    }

    /**
     * The API is asked and fails. The cache is read again then, since another process may have saved rules in the
     * meantime, and gets the wait.
     */
    private function expectFailedLoad(): void
    {
        $this->expectCacheRead(null);
        $this->expectOnce($this->apiClient, 'getRules')->andThrow(new \RuntimeException('API unavailable'));
        $this->expectOnce($this->cache, 'get')->with('zenmanage_php_rules_v1')->andReturnNull();
        $this->expectOnce($this->cache, 'set')->with('zenmanage_php_rules_wait_v1', Mockery::type('string'), 3600 + 30 * 24 * 3600);
    }

    /**
     * @return \Mockery\Expectation
     */
    private function expectNever(Mockery\MockInterface $mock, string $method)
    {
        /** @var \Mockery\Expectation $expectation */
        $expectation = $mock->shouldReceive($method);

        return $expectation->never();
    }

    private function createManager(): FlagManager
    {
        /** @var \Zenmanage\Api\ApiClientInterface&\Mockery\MockInterface $apiClient */
        $apiClient = $this->apiClient;
        /** @var \Zenmanage\Cache\CacheInterface&\Mockery\MockInterface $cache */
        $cache = $this->cache;
        /** @var \Zenmanage\Rules\RuleEngineInterface&\Mockery\MockInterface $ruleEngine */
        $ruleEngine = $this->ruleEngine;

        return new FlagManager(
            apiClient: $apiClient,
            cache: $cache,
            ruleEngine: $ruleEngine,
            cacheTtl: 3600,
            logger: new NullLogger(),
        );
    }

    public function testAllUsesCachedRules(): void
    {
        $data = $this->loadFixture();

        $this->expectCacheRead(json_encode($data));
        $this->apiClient->shouldNotReceive('getRules');
        $this->expectNever($this->cache, 'set');

        $this->expectOnce($this->ruleEngine, 'evaluate')->andReturn(['boolean' => false]);

        $manager = $this->createManager();
        $flags = $manager->all();

        $this->assertCount(1, $flags);
        $this->assertFalse($flags[0]->asBool());
    }

    public function testAllFallsBackToDefaultsWhenRuleLoadingFails(): void
    {
        $this->expectFailedLoad();

        $defaults = DefaultsCollection::fromArray([
            'flag-a' => true,
            'flag-b' => 'fallback',
        ]);

        $manager = $this->createManager()->withDefaults($defaults);

        $flags = $manager->all();

        $this->assertCount(2, $flags);

        $byKey = [];
        foreach ($flags as $flag) {
            $byKey[$flag->getKey()] = $flag;
        }

        $this->assertTrue($byKey['flag-a']->asBool());
        $this->assertSame('fallback', $byKey['flag-b']->asString());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function flagArray(array $overrides = []): array
    {
        return array_merge([
            'version' => 'fla_test',
            'type' => 'boolean',
            'key' => 'test-flag',
            'name' => 'Test Flag',
            'target' => [
                'version' => 'tar_test',
                'expired_at' => null,
                'published_at' => '2026-01-15T00:00:00+00:00',
                'scheduled_at' => null,
                'value' => [
                    'version' => 'val_test',
                    'value' => ['boolean' => true],
                ],
            ],
            'rules' => [],
        ], $overrides);
    }

    public function testAllPreservesLoadedFlagOrder(): void
    {
        // Deliberately not alphabetical/insertion-friendly, so a keyed-map
        // implementation can't accidentally pass by sorting.
        $keys = ['zebra-flag', 'apple-flag', 'middle-flag'];

        $data = [
            'version' => 'v1',
            'flags' => array_map(fn (string $key) => $this->flagArray(['key' => $key]), $keys),
        ];

        $this->expectCacheRead(json_encode($data));
        $this->apiClient->shouldNotReceive('getRules');
        $this->expectNever($this->cache, 'set');

        /** @var \Mockery\Expectation $evaluate */
        $evaluate = $this->ruleEngine->shouldReceive('evaluate');
        $evaluate->andReturn(['boolean' => true]);

        $manager = $this->createManager();
        $flags = $manager->all();

        $this->assertSame($keys, array_map(fn ($flag) => $flag->getKey(), $flags));
    }

    public function testAllMergesDefaultsForKeysMissingFromLoadedFlags(): void
    {
        $this->expectCacheRead(null);
        $this->expectOnce($this->apiClient, 'getRules')->andReturn($this->fixtureResponse());
        $this->expectSavedRules();

        $this->expectOnce($this->ruleEngine, 'evaluate')->andReturn(['boolean' => true]);

        $defaults = DefaultsCollection::fromArray([
            'test-feature' => false,
            'other-flag' => 'default-value',
        ]);

        $manager = $this->createManager()->withDefaults($defaults);

        $flags = $manager->all();

        $this->assertCount(2, $flags);

        $byKey = [];
        foreach ($flags as $flag) {
            $byKey[$flag->getKey()] = $flag;
        }

        // The loaded flag's evaluated value takes priority over its default entry
        $this->assertTrue($byKey['test-feature']->asBool());
        $this->assertSame('default-value', $byKey['other-flag']->asString());
    }

    public function testSingleUsesApiWhenCacheMissingAndReportsUsage(): void
    {
        $this->expectCacheRead(null);
        $this->expectOnce($this->apiClient, 'getRules')->andReturn($this->fixtureResponse());
        $this->expectSavedRules();

        $context = Context::single('user', 'user-123');
        $this->expectOnce($this->apiClient, 'reportUsage')->with('test-feature', $context, null);

        $this->expectOnce($this->ruleEngine, 'evaluate')->andReturn(['boolean' => true]);

        $manager = $this->createManager();
        $flag = $manager->withContext($context)->single('test-feature');

        $this->assertTrue($flag->asBool());
        $this->assertSame('test-feature', $flag->getKey());
    }

    public function testSingleReportsNullDefaultWhenFlagIsFoundAndNoDefaultProvided(): void
    {
        $this->expectCacheRead(null);
        $this->expectOnce($this->apiClient, 'getRules')->andReturn($this->fixtureResponse());
        $this->expectSavedRules();

        $this->expectOnce($this->apiClient, 'reportUsage')->with('test-feature', null, null);

        $this->expectOnce($this->ruleEngine, 'evaluate')->andReturn(['boolean' => true]);

        $manager = $this->createManager();
        $flag = $manager->single('test-feature');

        $this->assertTrue($flag->asBool());
    }

    public function testSingleReportsInlineDefaultWhenFlagIsFound(): void
    {
        $this->expectCacheRead(null);
        $this->expectOnce($this->apiClient, 'getRules')->andReturn($this->fixtureResponse());
        $this->expectSavedRules();

        $this->expectOnce($this->apiClient, 'reportUsage')->with('test-feature', null, false);

        $this->expectOnce($this->ruleEngine, 'evaluate')->andReturn(['boolean' => true]);

        $manager = $this->createManager();
        $flag = $manager->single('test-feature', false);

        $this->assertTrue($flag->asBool());
    }

    public function testSingleReportsCollectionDefaultWhenFlagIsFound(): void
    {
        $this->expectCacheRead(null);
        $this->expectOnce($this->apiClient, 'getRules')->andReturn($this->fixtureResponse());
        $this->expectSavedRules();

        $this->expectOnce($this->apiClient, 'reportUsage')->with('test-feature', null, false);

        $this->expectOnce($this->ruleEngine, 'evaluate')->andReturn(['boolean' => true]);

        $defaults = DefaultsCollection::fromArray(['test-feature' => false]);

        $manager = $this->createManager()->withDefaults($defaults);
        $flag = $manager->single('test-feature');

        $this->assertTrue($flag->asBool());
    }

    public function testSingleThrowsWhenFlagMissingAndNoDefaults(): void
    {
        $this->expectCacheRead(null);
        $this->expectOnce($this->apiClient, 'getRules')->andReturn(new RulesResponse('v1', []));
        $this->expectSavedRules();
        $this->expectNever($this->apiClient, 'reportUsage');

        $manager = $this->createManager();

        $this->expectException(EvaluationException::class);
        $manager->single('missing-flag');
    }

    public function testSingleFallsBackToCollectionDefaultWhenRuleLoadingFails(): void
    {
        $this->expectFailedLoad();

        $this->expectOnce($this->apiClient, 'reportUsage')->with('test-feature', null, 'collection-default');

        $defaults = DefaultsCollection::fromArray(['test-feature' => 'collection-default']);

        $manager = $this->createManager()->withDefaults($defaults);
        $flag = $manager->single('test-feature');

        $this->assertSame('collection-default', $flag->asString());
    }

    public function testSingleThrowsWhenRuleLoadingFailsAndNoDefaults(): void
    {
        $this->expectFailedLoad();
        $this->expectNever($this->apiClient, 'reportUsage');

        $manager = $this->createManager();

        $this->expectException(EvaluationException::class);
        $manager->single('missing-flag');
    }

    public function testRefreshRulesReloadsFromApi(): void
    {
        $this->expectOnce($this->apiClient, 'getRules')->andReturn($this->fixtureResponse());
        $this->expectSavedRules();

        $this->expectOnce($this->ruleEngine, 'evaluate')->andReturn(['boolean' => false]);

        $manager = $this->createManager();
        $manager->refreshRules();

        $flags = $manager->all();

        $this->assertCount(1, $flags);
        $this->assertFalse($flags[0]->asBool());
    }

    public function testCloneSeesParentRefresh(): void
    {
        $this->expectCacheRead(null);
        $this->expectOnce($this->apiClient, 'getRules')->andReturn($this->fixtureResponseWithBoolean(true));
        $this->expectOnce($this->apiClient, 'getRules')->andReturn($this->fixtureResponseWithBoolean(false));
        $this->expectSavedRules();
        $this->expectSavedRules();
        $this->apiClient->shouldReceive('reportUsage');

        /** @var \Mockery\Expectation $evaluateExpectation */
        $evaluateExpectation = $this->ruleEngine->shouldReceive('evaluate');
        $evaluateExpectation->andReturnUsing(
            fn (Flag $flag) => $flag->getTarget()->getValue()->getValue(),
        );

        $manager = $this->createManager();
        $clone = $manager->withContext(Context::single('user', 'user-123'));

        // The clone loads the rules before the parent refreshes them.
        $this->assertTrue($clone->single('test-feature')->asBool());

        $manager->refreshRules();

        $this->assertFalse($clone->single('test-feature')->asBool());
    }

    public function testParentSeesCloneRefresh(): void
    {
        $this->expectCacheRead(null);
        $this->expectOnce($this->apiClient, 'getRules')->andReturn($this->fixtureResponseWithBoolean(true));
        $this->expectOnce($this->apiClient, 'getRules')->andReturn($this->fixtureResponseWithBoolean(false));
        $this->expectSavedRules();
        $this->expectSavedRules();
        $this->apiClient->shouldReceive('reportUsage');

        /** @var \Mockery\Expectation $evaluateExpectation */
        $evaluateExpectation = $this->ruleEngine->shouldReceive('evaluate');
        $evaluateExpectation->andReturnUsing(
            fn (Flag $flag) => $flag->getTarget()->getValue()->getValue(),
        );

        $manager = $this->createManager();
        $clone = $manager->withContext(Context::single('user', 'user-123'));

        // The parent loads the rules before the clone refreshes them.
        $this->assertTrue($manager->single('test-feature')->asBool());

        $clone->refreshRules();

        $this->assertFalse($manager->single('test-feature')->asBool());
    }

    public function testInvalidCachedJsonFallsBackToApi(): void
    {
        $this->expectCacheRead('{invalid json');
        $this->expectOnce($this->apiClient, 'getRules')->andReturn($this->fixtureResponse());
        $this->expectSavedRules();

        $this->expectOnce($this->ruleEngine, 'evaluate')->andReturn(['boolean' => true]);

        $manager = $this->createManager();
        $flags = $manager->all();

        $this->assertCount(1, $flags);
        $this->assertTrue($flags[0]->asBool());
    }

    public function testReportUsageCanBeCalledDirectlyWithoutContext(): void
    {
        $this->expectNever($this->cache, 'get');
        $this->apiClient->shouldNotReceive('getRules');
        $this->expectOnce($this->apiClient, 'reportUsage')->with('some-flag', null, null);

        $this->createManager()->reportUsage('some-flag', null);

        // Assertion is enforced by Mockery expectation above (verified in tearDown)
        $this->addToAssertionCount(1);
    }
}
