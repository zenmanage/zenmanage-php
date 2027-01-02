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
use Zenmanage\Flags\Context\Attribute;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Flags\DefaultsCollection;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Flags\RolloutBucket;
use Zenmanage\Rules\RuleEngine;

/**
 * ZEN-2249: when the rules file says it lists the identifiers of its context and segment rules as digests, the SDK
 * hashes the identifier of the evaluating context the same way and compares digests. Every case runs three ways: from a
 * downloaded file, from a cached one, and from the cache a first manager wrote itself.
 */
final class HashedIdentifiersTest extends TestCase
{
    private const SALT = '0123456789abcdef0123456789abcdef';

    // sha256(SALT . ':' . identifier), the shared vectors of the spec.
    private const USER_123 = '713c00343f48e46d8df004d15f113adefc282f0ee4f911978ac1e5eee565dd63';
    private const ALICE = 'b1e9eb041fcabf4b96691134e65f11b0d6b22a2783af6f57bb588e921671fe2a';
    private const ALICE_CAPITALIZED = '8604eedc393f685684a24591a7db2341900a115bf77872b0a38d2c4553c359de';
    private const JURGEN = 'bc8f579e2970c047f464d0be6675fda9c079e6ecb9393065b8502fec30ecaa2b';
    private const USER_123_LEADING_SPACE = '72e6d1fd45e32ea0a198ddcdf216ffaeddc9c6071e202c4fe746752ecc1f9da4';

    protected function tearDown(): void
    {
        Mockery::close();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return ['downloaded' => ['download'], 'cached' => ['cache'], 'read back' => ['roundtrip']];
    }

    #[DataProvider('sources')]
    public function testAContextRuleMatchesTheListedIdentifierOnly(string $source): void
    {
        $manager = $this->manager($source, [$this->flagWith('context', 'equal', [['identifier' => self::USER_123, 'type' => 'user']])]);

        $this->assertSame('rule', $manager->withContext(Context::single('user', 'user-123'))->single('mode')->asString());
        $this->assertSame('target', $manager->withContext(Context::single('user', 'user-456'))->single('mode')->asString());
        // The digest is not an identifier a caller can give to get the rule's value.
        $this->assertSame('target', $manager->withContext(Context::single('user', self::USER_123))->single('mode')->asString());
    }

    #[DataProvider('sources')]
    public function testAnEntryKeepsItsContextType(string $source): void
    {
        $manager = $this->manager($source, [
            $this->flagWith('context', 'in', [['identifier' => self::USER_123, 'type' => 'organization']]),
        ]);

        $this->assertSame('rule', $manager->withContext(Context::single('organization', 'user-123'))->single('mode')->asString());
        $this->assertSame('target', $manager->withContext(Context::single('user', 'user-123'))->single('mode')->asString());
    }

    #[DataProvider('sources')]
    public function testAnEntryWithoutATypeAppliesToEveryType(string $source): void
    {
        $manager = $this->manager($source, [
            $this->flagWith('context', 'in', [['identifier' => self::USER_123, 'type' => null]]),
        ]);

        $this->assertSame('rule', $manager->withContext(Context::single('organization', 'user-123'))->single('mode')->asString());
        $this->assertSame('rule', $manager->withContext(Context::single('user', 'user-123'))->single('mode')->asString());
    }

    #[DataProvider('sources')]
    public function testASegmentMatchesItsMembers(string $source): void
    {
        $members = [
            ['identifier' => self::ALICE, 'type' => 'user'],
            // A lookup value has no type.
            ['identifier' => self::USER_123, 'type' => null],
        ];
        $manager = $this->manager($source, [
            $this->flagWith('segment', 'in', $members),
            $this->flagWith('segment', 'notin', $members, 'outside'),
        ]);

        $alice = $manager->withContext(Context::single('user', 'alice@example.com'));
        $lookup = $manager->withContext(Context::single('organization', 'user-123'));
        $stranger = $manager->withContext(Context::single('user', 'bob@example.com'));

        $this->assertSame('rule', $alice->single('mode')->asString());
        $this->assertSame('rule', $lookup->single('mode')->asString());
        $this->assertSame('target', $stranger->single('mode')->asString());
        $this->assertSame('target', $alice->single('outside')->asString());
        $this->assertSame('outside', $stranger->single('outside')->asString());
    }

    #[DataProvider('sources')]
    public function testAnEmptySegmentStillHasNoMembers(string $source): void
    {
        $manager = $this->manager($source, [
            $this->flagWith('segment', 'in', [], 'member'),
            $this->flagWith('segment', 'notin', [], 'outside'),
        ]);
        $context = Context::single('user', 'user-123');

        $this->assertSame('target', $manager->withContext($context)->single('member')->asString());
        $this->assertSame('outside', $manager->withContext($context)->single('outside')->asString());
    }

    #[DataProvider('sources')]
    public function testNegatedComparersMatchWhoIsNotListed(string $source): void
    {
        $manager = $this->manager($source, [
            $this->flagWith('context', 'notequal', [['identifier' => self::USER_123, 'type' => 'user']]),
        ]);

        $this->assertSame('target', $manager->withContext(Context::single('user', 'user-123'))->single('mode')->asString());
        $this->assertSame('rule', $manager->withContext(Context::single('user', 'user-456'))->single('mode')->asString());
    }

    #[DataProvider('sources')]
    public function testOtherComparersNeverMatchAListOfDigests(string $source): void
    {
        foreach (['contains', 'startswith', 'endswith', 'regex', 'notcontains', 'gt'] as $comparer) {
            $manager = $this->manager($source, [
                $this->flagWith('context', $comparer, [['identifier' => substr(self::USER_123, 0, 8), 'type' => 'user']]),
                $this->flagWith('segment', $comparer, [['identifier' => '.*', 'type' => 'user']], 'segment'),
            ]);
            $context = $manager->withContext(Context::single('user', 'user-123'));

            $this->assertSame('target', $context->single('mode')->asString(), $comparer);
            $this->assertSame('target', $context->single('segment')->asString(), $comparer);
        }
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function identifiersHashedAsGiven(): array
    {
        $cases = [];

        foreach (['download', 'cache', 'roundtrip'] as $source) {
            $cases["{$source}: non-ASCII"] = [$source, 'jürgen-😀', self::JURGEN, 'jurgen-😀'];
            $cases["{$source}: mixed case"] = [$source, 'Alice@example.com', self::ALICE_CAPITALIZED, 'alice@example.com'];
            $cases["{$source}: leading space"] = [$source, ' user-123', self::USER_123_LEADING_SPACE, 'user-123'];
        }

        return $cases;
    }

    #[DataProvider('identifiersHashedAsGiven')]
    public function testAnIdentifierIsHashedAsGiven(string $source, string $listed, string $digest, string $lookalike): void
    {
        $manager = $this->manager($source, [$this->flagWith('context', 'equal', [['identifier' => $digest, 'type' => 'user']])]);

        $this->assertSame('rule', $manager->withContext(Context::single('user', $listed))->single('mode')->asString());
        $this->assertSame('target', $manager->withContext(Context::single('user', $lookalike))->single('mode')->asString());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function contextsWithoutAnIdentifier(): array
    {
        $cases = [];

        foreach (['download', 'cache', 'roundtrip'] as $source) {
            foreach (['no identifier', 'empty identifier', 'no context at all'] as $which) {
                $cases["{$source}: {$which}"] = [$source, $which];
            }
        }

        return $cases;
    }

    #[DataProvider('contextsWithoutAnIdentifier')]
    public function testAContextWithoutAnIdentifierMatchesNoIdentifierRule(string $source, string $which): void
    {
        $manager = $this->manager($source, [
            $this->flagWith('context', 'equal', [['identifier' => self::USER_123, 'type' => 'user']], 'equal'),
            $this->flagWith('context', 'notequal', [['identifier' => self::USER_123, 'type' => 'user']], 'notequal'),
            $this->flagWith('segment', 'in', [['identifier' => self::USER_123, 'type' => 'user']], 'in'),
            $this->flagWith('segment', 'notin', [['identifier' => self::USER_123, 'type' => 'user']], 'notin'),
        ]);
        $scoped = match ($which) {
            'no identifier' => $manager->withContext(new Context('user', 'Nobody')),
            'empty identifier' => $manager->withContext(Context::single('user', '')),
            default => $manager,
        };

        foreach (['equal', 'notequal', 'in', 'notin'] as $key) {
            $this->assertSame('target', $scoped->single($key)->asString(), $key);
        }
    }

    #[DataProvider('sources')]
    public function testAttributeRulesAreNotHashed(string $source): void
    {
        $flag = $this->flagWith('attribute', 'equal', ['user-123'], 'mode', 'plan');
        $manager = $this->manager($source, [$flag]);
        $context = new Context('user', null, 'someone', [new Attribute('plan', ['user-123'])]);

        $this->assertSame('rule', $manager->withContext($context)->single('mode')->asString());
        $this->assertSame('target', $manager->withContext(new Context('user', null, 'someone', [new Attribute('plan', [self::USER_123])]))->single('mode')->asString());
    }

    #[DataProvider('sources')]
    public function testARolloutBucketsOnTheRawIdentifier(string $source): void
    {
        $percentage = 50;
        $salt = 'rollout-salt';
        // Both identifiers are hashed by the file and bucketed by the SDK, so the one found here is in the bucket
        // by its raw identifier and out of it by its digest: bucketing the digest would serve the other value.
        [$inByRaw, $outByRaw] = $this->identifiersBucketedApart($salt, $percentage);

        $flag = $this->flagWith('context', 'equal', [], 'mode');
        $flag['rollout'] = [
            'version' => 'rol_1',
            'percentage' => $percentage,
            'salt' => $salt,
            'status' => 'active',
            'target' => $this->target('rollout-target'),
            'rules' => [],
        ];
        $manager = $this->manager($source, [$flag]);

        $this->assertSame('rollout-target', $manager->withContext(Context::single('user', $inByRaw))->single('mode')->asString());
        $this->assertSame('target', $manager->withContext(Context::single('user', $outByRaw))->single('mode')->asString());
    }

    /**
     * A rollout's rules are hashed like the flag's own.
     */
    #[DataProvider('sources')]
    public function testTheRulesOfARolloutMatchHashedIdentifiers(string $source): void
    {
        $flag = $this->flagWith('context', 'equal', [], 'mode');
        $flag['rollout'] = [
            'version' => 'rol_1',
            'percentage' => 100,
            'salt' => 'salt',
            'status' => 'active',
            'target' => $this->target('rollout-target'),
            'rules' => [$this->rule(1, 'context', null, 'equal', [['identifier' => self::USER_123, 'type' => 'user']], 'rollout-rule')],
        ];
        $manager = $this->manager($source, [$flag]);

        $this->assertSame('rollout-rule', $manager->withContext(Context::single('user', 'user-123'))->single('mode')->asString());
        $this->assertSame('rollout-target', $manager->withContext(Context::single('user', 'user-456'))->single('mode')->asString());
    }

    #[DataProvider('sources')]
    public function testFilesWithoutTheMarkerAreUnchanged(string $source): void
    {
        $manager = $this->manager($source, [
            $this->flagWith('context', 'equal', [['identifier' => 'user-123', 'type' => 'user']], 'context'),
            $this->flagWith('segment', 'in', [['identifier' => 'alice@example.com', 'type' => 'user']], 'segment'),
        ], null);

        $this->assertSame('context', $manager->withContext(Context::single('user', 'user-123'))->single('context')->asString());
        $this->assertSame('segment', $manager->withContext(Context::single('user', 'alice@example.com'))->single('segment')->asString());
        $this->assertSame('target', $manager->withContext(Context::single('user', 'user-456'))->single('context')->asString());
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function unusableMarkers(): array
    {
        $markers = [
            'an unknown algorithm' => ['algorithm' => 'sha512', 'salt' => self::SALT],
            'an algorithm in capitals' => ['algorithm' => 'SHA256', 'salt' => self::SALT],
            'no algorithm' => ['salt' => self::SALT],
            'no salt' => ['algorithm' => 'sha256'],
            'a numeric salt' => ['algorithm' => 'sha256', 'salt' => 12345],
            'an empty salt' => ['algorithm' => 'sha256', 'salt' => ''],
            'a null salt' => ['algorithm' => 'sha256', 'salt' => null],
            'an empty marker' => [],
            'a marker that is not an object' => 'sha256',
        ];
        $cases = [];

        foreach (['download', 'cache', 'roundtrip'] as $source) {
            foreach ($markers as $name => $marker) {
                $cases["{$source}: {$name}"] = [$source, $marker];
            }
        }

        return $cases;
    }

    #[DataProvider('unusableMarkers')]
    public function testAMarkerThatCannotBeUsedStopsContextAndSegmentRulesOnly(string $source, mixed $marker): void
    {
        $listed = [['identifier' => self::USER_123, 'type' => 'user']];
        $flags = [
            $this->flagWith('context', 'equal', $listed, 'equal'),
            $this->flagWith('context', 'notequal', $listed, 'notequal'),
            $this->flagWith('segment', 'in', $listed, 'in'),
            $this->flagWith('segment', 'notin', $listed, 'notin'),
            $this->flagWith('attribute', 'equal', ['gold'], 'attribute', 'plan'),
            $this->flagWith('context', 'equal', [], 'rollout'),
        ];
        $flags[5]['rollout'] = [
            'version' => 'rol_1',
            'percentage' => 100,
            'salt' => 'salt',
            'status' => 'active',
            'target' => $this->target('rollout-target'),
            'rules' => [],
        ];
        $logger = $this->recordingLogger();
        $manager = $this->manager($source, $flags, $marker, $logger);

        foreach (['user-123', 'user-456'] as $identifier) {
            $context = new Context('user', null, $identifier, [new Attribute('plan', ['gold'])]);

            foreach (['equal', 'notequal', 'in', 'notin'] as $key) {
                $this->assertSame('target', $manager->withContext($context)->single($key)->asString(), "{$key} for {$identifier}");
            }

            // Attribute rules, rollouts and the flag's own value still work.
            $this->assertSame('attribute', $manager->withContext($context)->single('attribute')->asString());
            $this->assertSame('rollout-target', $manager->withContext($context)->single('rollout')->asString());
        }

        $this->assertCount(1, $logger->warnings);
    }

    public function testTheWarningIsLoggedOnceAcrossClonedManagers(): void
    {
        $logger = $this->recordingLogger();
        $listed = [['identifier' => self::USER_123, 'type' => 'user']];
        $manager = $this->manager('cache', [$this->flagWith('context', 'equal', $listed)], ['algorithm' => 'sha512', 'salt' => self::SALT], $logger);

        foreach (['user-1', 'user-2', 'user-3'] as $identifier) {
            $manager->withContext(Context::single('user', $identifier))->single('mode');
            $manager->withContext(Context::single('user', $identifier))->withDefaults(new DefaultsCollection())->all();
        }

        $this->assertCount(1, $logger->warnings);
    }

    public function testAUsableMarkerLogsNoWarning(): void
    {
        $logger = $this->recordingLogger();
        $manager = $this->manager('download', [$this->flagWith('context', 'equal', [['identifier' => self::USER_123, 'type' => 'user']])], $this->marker(), $logger);

        $manager->withContext(Context::single('user', 'user-123'))->single('mode');

        $this->assertSame([], $logger->warnings);
    }

    public function testTheMarkerIsCachedWithTheFlags(): void
    {
        $cache = new InMemoryCache();
        $manager = $this->managerWith($cache, $this->file([$this->flagWith('context', 'equal', [['identifier' => self::USER_123, 'type' => 'user']])]), 'download');

        $manager->withContext(Context::single('user', 'user-123'))->single('mode');

        $cached = $this->cachedFile($cache);
        $this->assertSame(['algorithm' => 'sha256', 'salt' => self::SALT], $cached['identifier_hash']);
        // The digests are what is cached, not the identifiers.
        $this->assertStringContainsString(self::USER_123, (string) json_encode($cached['flags']));
    }

    public function testAFileWithoutTheMarkerIsCachedWithout(): void
    {
        $cache = new InMemoryCache();
        $manager = $this->managerWith($cache, $this->file([$this->flagWith('context', 'equal', [['identifier' => 'user-123', 'type' => 'user']])], null), 'download');

        $manager->withContext(Context::single('user', 'user-123'))->single('mode');

        $this->assertArrayNotHasKey('identifier_hash', $this->cachedFile($cache));
    }

    public function testAnUnusableMarkerIsCachedAndStaysUnusable(): void
    {
        $cache = new InMemoryCache();
        $flags = [$this->flagWith('context', 'notequal', [['identifier' => self::USER_123, 'type' => 'user']])];
        $this->managerWith($cache, $this->file($flags, ['algorithm' => 'sha512', 'salt' => self::SALT]), 'download')
            ->withContext(Context::single('user', 'user-456'))
            ->single('mode');

        $reader = $this->managerWith($cache, $this->file($flags), 'reuse');

        $this->assertSame('target', $reader->withContext(Context::single('user', 'user-456'))->single('mode')->asString());
    }

    public function testACacheWrittenBeforeTheUpgradeIsNotRead(): void
    {
        $cache = new InMemoryCache();
        $oldFile = $this->file([$this->flagWith('context', 'equal', [['identifier' => 'user-123', 'type' => 'user']])], null);
        $cache->set('zenmanage_rules', json_encode($oldFile, JSON_THROW_ON_ERROR), 3600);
        $hashedFile = $this->file([$this->flagWith('context', 'equal', [['identifier' => self::USER_123, 'type' => 'user']])]);

        $manager = $this->managerWith($cache, $hashedFile, 'download');

        // The hashed file was downloaded, not the old cache read: raw comparison would not match its digest.
        $this->assertSame('rule', $manager->withContext(Context::single('user', 'user-123'))->single('mode')->asString());
        $this->assertNotNull($cache->get('zenmanage_php_rules_v1'));
    }

    public function testARefreshReplacesTheMarkerWithTheFlags(): void
    {
        $listed = [['identifier' => self::USER_123, 'type' => 'user']];
        $raw = [['identifier' => 'user-123', 'type' => 'user']];
        $cache = new InMemoryCache();
        /** @var \Mockery\MockInterface&ApiClientInterface $apiClient */
        $apiClient = Mockery::mock(ApiClientInterface::class);
        /** @var \Mockery\Expectation $report */
        $report = $apiClient->shouldReceive('reportUsage');
        $report->andReturnNull();
        /** @var \Mockery\Expectation $rules */
        $rules = $apiClient->shouldReceive('getRules');
        $rules->andReturn(
            RulesResponse::fromArray($this->file([$this->flagWith('context', 'equal', $listed)])),
            RulesResponse::fromArray($this->file([$this->flagWith('context', 'equal', $raw)], null)),
            RulesResponse::fromArray($this->file([$this->flagWith('context', 'equal', $listed)])),
        );
        $manager = (new FlagManager($apiClient, $cache, new RuleEngine(), 3600))->withContext(Context::single('user', 'user-123'));

        $this->assertSame('rule', $manager->single('mode')->asString());

        // A file without the marker clears the salt of the one before it: raw identifiers are compared again.
        $manager->refreshRules();
        $this->assertSame('rule', $manager->single('mode')->asString());
        $this->assertArrayNotHasKey('identifier_hash', $this->cachedFile($cache));

        $manager->refreshRules();
        $this->assertSame('rule', $manager->single('mode')->asString());
        $this->assertArrayHasKey('identifier_hash', $this->cachedFile($cache));
    }

    public function testAnotherSaltGivesAnotherDigest(): void
    {
        $flags = [$this->flagWith('context', 'equal', [['identifier' => self::USER_123, 'type' => 'user']])];
        $manager = $this->manager('download', $flags, ['algorithm' => 'sha256', 'salt' => 'another-salt']);

        $this->assertSame('target', $manager->withContext(Context::single('user', 'user-123'))->single('mode')->asString());
    }

    public function testAllEvaluatesWithTheMarker(): void
    {
        $manager = $this->manager('cache', [
            $this->flagWith('context', 'equal', [['identifier' => self::USER_123, 'type' => 'user']], 'first'),
        ]);

        $flags = $manager->withContext(Context::single('user', 'user-123'))->all();

        $this->assertCount(1, $flags);
        $this->assertSame('first', $flags[0]->asString());
    }

    /**
     * What the SDK wrote to the cache.
     *
     * @return array<string, mixed>
     */
    private function cachedFile(InMemoryCache $cache): array
    {
        $cached = json_decode((string) $cache->get('zenmanage_php_rules_v1'), true);
        $this->assertIsArray($cached);

        return $cached;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function identifiersBucketedApart(string $salt, int $percentage): array
    {
        $in = null;
        $out = null;

        for ($i = 0; $i < 2000 && ($in === null || $out === null); $i++) {
            $identifier = "candidate-{$i}";
            $digest = hash('sha256', self::SALT . ':' . $identifier);
            $inByRaw = RolloutBucket::isInBucket($salt, $identifier, $percentage);
            $inByDigest = RolloutBucket::isInBucket($salt, $digest, $percentage);

            if ($inByRaw === true && $inByDigest === false) {
                $in ??= $identifier;
            }

            if ($inByRaw === false && $inByDigest === true) {
                $out ??= $identifier;
            }
        }

        $this->assertNotNull($in);
        $this->assertNotNull($out);

        return [$in, $out];
    }

    /**
     * @return array{algorithm: string, salt: string}
     */
    private function marker(): array
    {
        return ['algorithm' => 'sha256', 'salt' => self::SALT];
    }

    /**
     * @return AbstractLogger&object{warnings: list<string>}
     */
    private function recordingLogger(): AbstractLogger
    {
        return new class () extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            /**
             * @param array<array-key, mixed> $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings[] = (string) $message;
                }
            }
        };
    }

    /**
     * @param list<array<string, mixed>> $flags
     * @param mixed $marker The value of `identifier_hash`, or null for a file without the marker
     *
     * @return array<string, mixed>
     */
    private function file(array $flags, mixed $marker = false): array
    {
        $file = ['version' => '2026-02-24', 'flags' => $flags];
        $marker = $marker === false ? $this->marker() : $marker;

        if ($marker !== null) {
            $file['identifier_hash'] = $marker;
        }

        return $file;
    }

    /**
     * @param list<array<string, mixed>> $flags
     * @param mixed $marker The value of `identifier_hash`, or null for a file without the marker
     */
    private function manager(string $source, array $flags, mixed $marker = false, ?AbstractLogger $logger = null): FlagManager
    {
        $cache = new InMemoryCache();
        if ($source === 'roundtrip') {
            // The first manager downloads the file and writes it to the cache; the one returned reads it back.
            $this->managerWith($cache, $this->file($flags, $marker), 'download')->all();

            return $this->managerWith($cache, $this->file($flags, $marker), 'reuse', $logger);
        }

        return $this->managerWith($cache, $this->file($flags, $marker), $source, $logger);
    }

    /**
     * @param array<string, mixed> $file
     */
    private function managerWith(InMemoryCache $cache, array $file, string $source, ?AbstractLogger $logger = null): FlagManager
    {
        /** @var \Mockery\MockInterface&ApiClientInterface $apiClient */
        $apiClient = Mockery::mock(ApiClientInterface::class);
        /** @var \Mockery\Expectation $report */
        $report = $apiClient->shouldReceive('reportUsage');
        $report->andReturnNull();

        if ($source === 'cache' || $source === 'reuse') {
            // 'reuse' reads what is in the cache already, which an earlier manager wrote.
            if ($source === 'cache') {
                $cache->set('zenmanage_php_rules_v1', json_encode($file, JSON_THROW_ON_ERROR), 3600);
            }

            $apiClient->shouldNotReceive('getRules');
        } else {
            /** @var \Mockery\Expectation $rules */
            $rules = $apiClient->shouldReceive('getRules');
            $rules->andReturn(RulesResponse::fromArray($file));
        }

        return $logger === null
            ? new FlagManager($apiClient, $cache, new RuleEngine(), 3600)
            : new FlagManager($apiClient, $cache, new RuleEngine(), 3600, $logger);
    }

    /**
     * A string flag with one rule on the selector. The flag `mode` serves 'rule' to a context the rule matches, any other
     * flag serves its own key, so one file can hold several. Every flag serves 'target' to the rest.
     *
     * @param list<mixed> $values
     *
     * @return array<string, mixed>
     */
    private function flagWith(string $selector, string $comparer, array $values, string $key = 'mode', ?string $subtype = null): array
    {
        $serves = $key === 'mode' ? 'rule' : $key;

        return [
            'version' => 'fla_1',
            'type' => 'string',
            'key' => $key,
            'name' => $key,
            'target' => $this->target('target'),
            'rules' => [$this->rule(1, $selector, $subtype, $comparer, $values, $serves)],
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
