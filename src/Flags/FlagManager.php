<?php

declare(strict_types=1);

namespace Zenmanage\Flags;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Zenmanage\Api\ApiClientInterface;
use Zenmanage\Cache\CacheInterface;
use Zenmanage\Exception\EvaluationException;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Rules\IdentifierHash;
use Zenmanage\Rules\RuleEngineInterface;

/**
 * Main flag manager that orchestrates fetching, caching, and evaluating flags.
 */
final class FlagManager implements FlagManagerInterface
{
    /**
     * Where the rules are cached. Not the key releases before 5.5.0 used (`zenmanage_rules`): a file cached by this
     * release can hold hashed identifiers, which an older release would compare with raw ones if an app went back to
     * it. Those releases never read this key and this one never reads theirs, so the first load after an upgrade
     * fetches the rules once.
     */
    private const CACHE_KEY = 'zenmanage_rules_v2';

    /**
     * Flag `type` values this SDK release knows how to evaluate. A rules payload
     * may include a flag type introduced after this SDK was released — such
     * flags are treated as if they weren't present in the payload at all, so
     * callers fall through to their own default handling instead of receiving
     * a nonsensical evaluated value.
     *
     * @var string[]
     */
    private const KNOWN_FLAG_TYPES = ['boolean', 'string', 'number', 'json'];

    /** @var array<string, Flag>|null */
    private ?array $flags = null;

    /**
     * The marker of the loaded rules, when their context and segment identifiers are digests. Always set together
     * with $flags, from the same file, because its salt is what made those digests.
     */
    private ?IdentifierHash $identifierHash = null;

    /**
     * Which warnings this manager has logged. Shared with the managers it is cloned into (a clone copies the object
     * handle), so a marker the release can't use is reported once, not once per context.
     *
     * @var \ArrayObject<string, true>
     */
    private readonly \ArrayObject $warned;

    private Context $context;

    private DefaultsCollection $defaults;

    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly CacheInterface $cache,
        private readonly RuleEngineInterface $ruleEngine,
        private readonly int $cacheTtl,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->context = new Context('anonymous');
        $this->defaults = new DefaultsCollection();
        $this->warned = new \ArrayObject();
    }

    public function all(): array
    {
        $evaluatedByKey = [];

        foreach ($this->loadFlagsOrFallBackToDefaults() as $key => $flag) {
            $evaluated = $this->evaluateFlag($flag);

            if ($evaluated !== null) {
                $evaluatedByKey[$key] = $evaluated;
            }
        }

        foreach ($this->defaults->all() as $key => $value) {
            if (array_key_exists($key, $evaluatedByKey) === false) {
                $evaluatedByKey[$key] = $this->createFlagFromDefault($key, $value);
            }
        }

        return array_values($evaluatedByKey);
    }

    public function single(string $key, mixed $default = null): Flag
    {
        $flags = $this->loadFlagsOrFallBackToDefaults();

        $evaluated = array_key_exists($key, $flags) === true ? $this->evaluateFlag($flags[$key]) : null;

        if ($evaluated !== null) {
            // Report usage for this flag, including the effective default (inline
            // parameter, falling back to a DefaultsCollection entry) so it's recorded
            // even when the flag was found and evaluated normally
            $this->reportUsage($key, $this->getUsageContext(), $this->resolveEffectiveDefault($key, $default));

            return $evaluated;
        }

        // Flag not found, or it has no value for this context (including when rule-loading failed outright): fall back
        // to the effective default (inline parameter, prioritized over a
        // DefaultsCollection entry), if one exists
        $effectiveDefault = $this->resolveEffectiveDefault($key, $default);

        if ($effectiveDefault !== null) {
            $flagFromDefault = $this->createFlagFromDefault($key, $effectiveDefault);
            // Report usage even for default values
            $this->reportUsage($key, $this->getUsageContext(), $effectiveDefault);

            return $flagFromDefault;
        }

        throw new EvaluationException("Flag not found: {$key}");
    }

    /**
     * Return a clone of this manager scoped to $context.
     *
     * The clone snapshots the parent's currently-loaded flags at the moment
     * it's created. Calling refreshRules() on either the clone or the parent
     * afterwards only updates that instance — the two do not share state, so
     * the other keeps evaluating against the flags it already had. This is
     * intentional: it keeps a scoped manager's results stable for its
     * lifetime instead of shifting underfoot from an unrelated refresh
     * elsewhere.
     */
    public function withContext(Context $context): self
    {
        $clone = clone $this;
        $clone->context = $context;

        return $clone;
    }

    /**
     * Return a clone of this manager scoped to $defaults.
     *
     * See withContext() for the clone/refresh isolation semantics — they
     * apply identically here.
     */
    public function withDefaults(DefaultsCollection $defaults): self
    {
        $clone = clone $this;
        $clone->defaults = $defaults;

        return $clone;
    }

    public function reportUsage(string $key, ?Context $context = null, mixed $defaultValue = null): void
    {
        $this->apiClient->reportUsage($key, $context, $defaultValue);
    }

    /**
     * Resolve the default value that would be used if this flag fell back,
     * prioritizing the inline parameter over a DefaultsCollection entry.
     */
    private function resolveEffectiveDefault(string $key, mixed $default): mixed
    {
        if ($default !== null) {
            return $default;
        }

        return $this->defaults->has($key) === true ? $this->defaults->get($key) : null;
    }

    private function getUsageContext(): ?Context
    {
        if (
            $this->context->getType() === 'anonymous'
            && $this->context->getName() === null
            && $this->context->getIdentifier() === null
            && $this->context->getAttributes() === []
        ) {
            return null;
        }

        return $this->context;
    }

    /**
     * Reload flags from the API into this instance only.
     *
     * A manager obtained via withContext()/withDefaults() does not share
     * flag storage with the instance it was cloned from, so refreshing one
     * never affects the other.
     */
    public function refreshRules(): void
    {
        $this->logger->info('Refreshing rules from API');

        $this->loadRulesFromApi();
    }

    /**
     * Load the current flag set, falling back to an empty array (so callers fall
     * through to their own defaults handling) if rule-loading fails outright.
     *
     * @return array<string, Flag>
     */
    private function loadFlagsOrFallBackToDefaults(): array
    {
        try {
            $this->ensureRulesLoaded();

            return $this->flags ?? [];
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to load rules, falling back to configured defaults', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Drop flags this SDK release can't use (an unrecognized or missing `type`, or no value to serve), and index the
     * survivors by key so single() can look a flag up directly instead of
     * scanning. These are treated as though they weren't returned by the API at
     * all, so both all() and single() fall through to their existing
     * default-handling / not-found paths instead of evaluating a value this SDK
     * can't interpret.
     *
     * Applied once per rule load/refresh (not per evaluation), so filtering
     * cost and the "skipping flag" log line don't scale with lookup volume.
     *
     * @param Flag[] $flags
     *
     * @return array<string, Flag>
     */
    private function filterUsableFlags(array $flags): array
    {
        $known = [];

        foreach ($flags as $flag) {
            if (in_array($flag->getType(), self::KNOWN_FLAG_TYPES, true) === false) {
                $this->logger->warning('Skipping flag with unrecognized type; falling back to default', [
                    'key' => $flag->getKey(),
                    'type' => $flag->getType(),
                ]);

                continue;
            }

            // A flag with no published value can still carry a rollout that has one.
            if (
                $flag->getTarget()->getValue()->hasContent() === false
                && ($flag->getRollout()?->getTarget()->getValue()->hasContent() ?? false) === false
            ) {
                $this->logger->warning('Skipping flag with no value; falling back to default', [
                    'key' => $flag->getKey(),
                ]);

                continue;
            }

            $known[$flag->getKey()] = $flag;
        }

        return $known;
    }

    /**
     * Ensure rules are loaded (from cache or API).
     */
    private function ensureRulesLoaded(): void
    {
        if ($this->flags !== null) {
            return;
        }

        // Try to load from cache first
        $cached = $this->cache->get(self::CACHE_KEY);

        if ($cached !== null) {
            $this->logger->debug('Loading rules from cache');

            try {
                $data = json_decode($cached, true);

                if (is_array($data) === true) {
                    $this->useRules(
                        $this->filterUsableFlags($this->parseFlags($data)),
                        IdentifierHash::fromMarker($data['identifier_hash'] ?? null),
                    );

                    return;
                }
            } catch (\Exception $e) {
                $this->logger->warning('Failed to parse cached rules', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Load from API
        $this->loadRulesFromApi();
    }

    /**
     * Load rules from the API and cache them.
     */
    private function loadRulesFromApi(): void
    {
        $this->logger->info('Fetching rules from API');

        $response = $this->apiClient->getRules();
        $this->useRules($this->filterUsableFlags($response->getFlags()), $response->getIdentifierHash());

        // Cache the rules, with the marker beside the flags it belongs to. A file without a marker is cached without
        // one, so the next read goes back to comparing raw identifiers.
        $data = [
            'version' => $response->getVersion(),
            'flags' => array_map(fn ($f) => $f->jsonSerialize(), $this->flags ?? []),
        ];

        if ($this->identifierHash !== null) {
            $data['identifier_hash'] = $this->identifierHash->jsonSerialize();
        }

        $this->cache->set(self::CACHE_KEY, json_encode($data) ?: '', $this->cacheTtl);

        $this->logger->info('Rules cached successfully', [
            'flag_count' => count($this->flags ?? []),
            'ttl' => $this->cacheTtl,
        ]);
    }

    /**
     * Replace the loaded rules. The flags and the marker are replaced together, never one without the other, so a salt
     * from one file is not kept with the flags of another and a file without a marker clears the previous one.
     *
     * @param array<string, Flag> $flags
     */
    private function useRules(array $flags, ?IdentifierHash $identifierHash): void
    {
        $this->flags = $flags;
        $this->identifierHash = $identifierHash;

        if ($identifierHash !== null && $identifierHash->isUsable() === false && $this->warned->offsetExists('identifier_hash') === false) {
            $this->warned->offsetSet('identifier_hash', true);
            $this->logger->warning(
                "The rules hash their identifiers in a way this release can't read; context and segment rules will not match",
                ['algorithm' => $identifierHash->getAlgorithm()],
            );
        }
    }

    /**
     * Parse flags from cached data.
     *
     * @param array<array-key, mixed> $data
     *
     * @return Flag[]
     */
    private function parseFlags(array $data): array
    {
        $flags = [];

        if (isset($data['flags']) === true && is_array($data['flags']) === true) {
            foreach ($data['flags'] as $flagData) {
                if (is_array($flagData) === false) {
                    continue;
                }

                try {
                    $flags[] = Flag::fromArray($flagData);
                } catch (\Exception $e) {
                    $this->logger->warning('Failed to parse flag', [
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $flags;
    }

    /**
     * Create a flag from a default value.
     */
    private function createFlagFromDefault(string $key, mixed $value): Flag
    {
        // Determine type from value
        $type = match (true) {
            is_bool($value) => 'boolean',
            is_int($value) || is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => 'json',
            default => 'string',
        };

        // Wrap value in appropriate format
        $wrappedValue = match ($type) {
            'boolean' => ['boolean' => $value],
            'number' => ['number' => $value],
            'json' => ['json' => $value],
            default => ['string' => $value],
        };

        $ruleValue = new \Zenmanage\Rules\RuleValue(
            version: 'default',
            value: $wrappedValue,
        );

        $target = new Target(
            version: 'default',
            expiredAt: null,
            publishedAt: null,
            scheduledAt: null,
            value: $ruleValue,
        );

        return new Flag(
            version: 'default',
            type: $type,
            key: $key,
            name: $key,
            target: $target,
            rules: [],
        );
    }

    /**
     * Evaluate a flag with the current context.
     *
     * When a rollout is active, the SDK determines which target/rules pair to use
     * by bucketing the context identifier against the rollout percentage.
     *
     * Returns null when the selected target has no value, or the value the rollout and rules chose is one this release
     * can't read for the flag's type, so the flag is treated as missing for this context.
     */
    private function evaluateFlag(Flag $flag): ?Flag
    {
        $rollout = $flag->getRollout();
        $target = $flag->getTarget();
        $rules = $flag->getRules();

        if ($rollout !== null) {
            // Rollout is active — determine which target to use via bucketing
            $contextIdentifier = $this->context->getIdentifier();
            $inBucket = RolloutBucket::isInBucket(
                $rollout->getSalt(),
                $contextIdentifier,
                $rollout->getPercentage(),
            );

            if ($inBucket === true) {
                // Context is in the rollout bucket — use rollout target & rules
                $target = $rollout->getTarget();
                $rules = $rollout->getRules();
            }
            // Otherwise keep the fallback target & rules
        }

        if ($target->getValue()->hasContent() === false) {
            return null;
        }

        // Build a temporary Flag object with the selected target/rules for rule evaluation
        $evaluationFlag = new Flag(
            version: $flag->getVersion(),
            type: $flag->getType(),
            key: $flag->getKey(),
            name: $flag->getName(),
            target: $target,
            rules: $rules,
            identifierHash: $this->identifierHash,
        );

        $evaluatedValue = $this->ruleEngine->evaluate($evaluationFlag, $this->context);

        // The value is checked after the rollout and the rules have chosen it, so a context that is served a value this
        // release can't read gets the flag as missing, while every other context is served as before.
        if ((new \Zenmanage\Rules\RuleValue($target->getValue()->getVersion(), $evaluatedValue))->isReadableAs($flag->getType()) === false) {
            $this->logger->debug("Flag has a value this SDK release can't read for this context; treating it as missing", [
                'key' => $flag->getKey(),
            ]);

            return null;
        }

        // Create a new flag with the evaluated value
        $newTarget = new Target(
            version: $target->getVersion(),
            expiredAt: $target->getExpiredAt(),
            publishedAt: $target->getPublishedAt(),
            scheduledAt: $target->getScheduledAt(),
            value: new \Zenmanage\Rules\RuleValue(
                version: $target->getValue()->getVersion(),
                value: $evaluatedValue,
            ),
        );

        return new Flag(
            version: $flag->getVersion(),
            type: $flag->getType(),
            key: $flag->getKey(),
            name: $flag->getName(),
            target: $newTarget,
            rules: $rules,
        );
    }
}
