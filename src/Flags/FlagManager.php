<?php

declare(strict_types=1);

namespace Zenmanage\Flags;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Zenmanage\Api\ApiClient;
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
     * The rules, and when they are loaded. A clone copies the handle, so a manager and all its copies share them.
     */
    private readonly RuleStore $rules;

    private Context $context;

    private DefaultsCollection $defaults;

    public function __construct(
        private readonly ApiClientInterface $apiClient,
        CacheInterface $cache,
        private readonly RuleEngineInterface $ruleEngine,
        int $cacheTtl,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->context = new Context('anonymous');
        $this->defaults = new DefaultsCollection();
        // An app's own API client doesn't say which environment it is for
        $environmentHash = $apiClient instanceof ApiClient ? $apiClient->environmentHash() : null;
        $this->rules = new RuleStore($apiClient, $cache, $cacheTtl, $logger, $environmentHash);
    }

    public function all(): array
    {
        $evaluatedByKey = [];
        $rules = $this->rules->current();

        foreach ($rules->flags ?? [] as $key => $flag) {
            $evaluated = $this->evaluateFlag($flag, $rules?->identifierHash);

            if ($evaluated !== null) {
                $evaluatedByKey[$key] = $evaluated;
            }
        }

        foreach ($this->defaults->all() as $key => $value) {
            if (array_key_exists($key, $evaluatedByKey) === false) {
                $evaluatedByKey[$key] = $this->createFlagFromDefault($key, $value);
            }
        }

        return array_map($this->reportingWhenRead(...), array_values($evaluatedByKey));
    }

    /**
     * Make a flag from all() send the report single() would have sent, when its value is first read.
     */
    private function reportingWhenRead(Flag $flag): Flag
    {
        $key = $flag->getKey();
        $context = $this->getUsageContext();
        // The app can add attributes to its context before the flag is read
        $context = $context === null ? null : clone $context;
        $default = $this->resolveEffectiveDefault($key, null);

        return $flag->reportingWhenRead(function () use ($key, $context, $default): void {
            try {
                $this->reportUsage($key, $context, $default);
            } catch (\Throwable $e) {
                // A read must not fail because of its report, or because of a logger that throws
                try {
                    $this->logger->debug('Failed to report flag usage', ['key' => $key, 'error' => $e->getMessage()]);
                } catch (\Throwable) {
                    return;
                }
            }
        });
    }

    public function single(string $key, mixed $default = null): Flag
    {
        $rules = $this->rules->current();
        $flag = $rules->flags[$key] ?? null;
        $evaluated = $flag !== null ? $this->evaluateFlag($flag, $rules?->identifierHash) : null;

        if ($evaluated !== null) {
            // Report usage for this flag, including the effective default (inline
            // parameter, falling back to a DefaultsCollection entry) so it's recorded
            // even when the flag was found and evaluated normally
            $this->reportUsage($key, $this->getUsageContext(), $this->resolveEffectiveDefault($key, $default));

            return $evaluated;
        }

        // Flag not found, or it has no value for this context (including when there are no rules): fall back
        // to the effective default (inline parameter, prioritized over a
        // DefaultsCollection entry), if one exists
        $effectiveDefault = $this->resolveEffectiveDefault($key, $default);

        if ($effectiveDefault !== null) {
            $flagFromDefault = $this->createFlagFromDefault($key, $effectiveDefault);
            // Report usage even for default values
            $this->reportUsage($key, $this->getUsageContext(), $effectiveDefault);

            return $flagFromDefault;
        }

        $error = $this->rules->lastError();

        if ($error === null) {
            throw new EvaluationException("Flag not found: {$key}");
        }

        $reason = $error->getMessage() === '' ? $error::class : $error->getMessage();

        throw new EvaluationException("Flag not found: {$key} (rules failed to load: {$reason})", 0, $error);
    }

    /**
     * Return a copy of this manager scoped to $context.
     *
     * A manager and every copy made from it share the rules. When one of them loads or refreshes the rules, all of them
     * evaluate with the new ones, also copies made before. Making a copy costs no request to the API.
     */
    public function withContext(Context $context): self
    {
        $clone = clone $this;
        $clone->context = $context;

        return $clone;
    }

    /**
     * Return a copy of this manager that serves $defaults for flags that are missing.
     *
     * It shares the rules with this manager, as a copy from withContext() does.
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
     * Load the rules from the API now, for this manager and every copy of it.
     *
     * It always asks the API, also during the wait after a failed load. If that fails it throws, evaluations go on with
     * the rules they had, and none of them asks again for 30 seconds, or for the cache TTL if that is shorter. It also
     * throws when the cache can't save the new rules, since other requests then don't get them. This manager does.
     */
    public function refreshRules(): void
    {
        $this->rules->refresh();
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
     *
     * @param IdentifierHash|null $identifierHash the marker of the rules file the flag is from
     */
    private function evaluateFlag(Flag $flag, ?IdentifierHash $identifierHash): ?Flag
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
            identifierHash: $identifierHash,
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
