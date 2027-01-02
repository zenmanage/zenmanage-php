<?php

declare(strict_types=1);

namespace Zenmanage\Flags;

use Psr\Log\LoggerInterface;
use Zenmanage\Api\ApiClientInterface;
use Zenmanage\Cache\CacheInterface;
use Zenmanage\Exception\FetchRulesException;
use Zenmanage\Rules\IdentifierHash;

/**
 * Holds the rules for a flag manager and all its copies, and loads them when they are due.
 *
 * - After a failed load, evaluations use the old rules, or the defaults, and don't ask again until a wait is over.
 * - A web request starts with nothing in memory, so the wait is in the cache too, in an entry of its own.
 * - The cache keeps the rules long after their TTL. Those are used only when the API can't be asked.
 *
 * Time within the process goes by a monotonic clock. Times in the cache are Unix times, because other processes read them.
 *
 * @internal
 */
final class RuleStore
{
    /**
     * The entry with the rules. The hash of the environment goes behind it, so environments can share a cache. Raise the
     * version when older releases must not read what this one saves. The keys of releases before this format are not
     * read, so the first load after an upgrade asks the API.
     */
    private const RULES_KEY = 'zenmanage_php_rules_v1';

    /** The field of the rules entry with the time the API was asked for them. */
    private const ASKED_AT = 'zenmanage_asked_at';

    /** The entry a failed load leaves for other processes. It is never deleted: newer rules outdate it. */
    private const WAIT_KEY = 'zenmanage_php_rules_wait_v1';

    /** How long no evaluation asks for the rules after a load failed, or the TTL if that is shorter. */
    private const WAIT_SECONDS = 30;

    /** How long past the TTL the cache keeps the rules, for requests while the API is down. */
    private const KEEP_SECONDS = 30 * 24 * 3600;

    /**
     * Flag `type` values this SDK release knows how to evaluate. A rules payload may include a flag type introduced
     * after this SDK was released. Such flags are treated as if they weren't in the payload at all, so callers get
     * their own default instead of a nonsensical value.
     */
    private const KNOWN_FLAG_TYPES = ['boolean', 'string', 'number', 'json'];

    private ?RuleSet $rules = null;

    /** The time in the cache entry that was last read or saved, as it is there, or null when it had none. */
    private ?float $entryTime = null;

    /**
     * The same, of the last entry that rules from the API have replaced. When saving those failed, the cache still has
     * that entry. It isn't newer then, even if the clock was set back since.
     */
    private ?float $replacedEntryTime = null;

    /** When evaluations load the rules again, on the monotonic clock. */
    private float $due = -INF;

    /** Why the last load failed, or null if it didn't. */
    private ?\Throwable $error = null;

    /**
     * When the API was asked by a refresh that failed, in Unix seconds. Saved rules from before it are the ones it was
     * to replace, so they are not used without asking the API, however new they are.
     */
    private ?float $refreshFailedAt = null;

    /** How often this process has asked the API, and which time brought the rules it loaded last. */
    private int $asked = 0;
    private int $answered = 0;

    /** Whether the cache failed since the last load began. That is logged once, and evaluations then leave it alone. */
    private bool $cacheFailed = false;

    /** @var array<string, true> what is loading the rules now: the main program, a fiber or a coroutine */
    private array $loading = [];

    /** How long rules are good for. Without a TTL, those in memory never expire. */
    private readonly float $lifetime;

    private readonly float $wait;

    private readonly WarningLedger $warned;

    private readonly string $rulesKey;

    private readonly string $waitKey;

    /**
     * @param string|null $environmentHash tells environments apart in a shared cache, or null when it isn't known
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly CacheInterface $cache,
        private readonly int $cacheTtl,
        private readonly LoggerInterface $logger,
        ?string $environmentHash = null,
    ) {
        $keyEnd = $environmentHash === null ? '' : "_{$environmentHash}";
        $this->rulesKey = self::RULES_KEY . $keyEnd;
        $this->waitKey = self::WAIT_KEY . $keyEnd;
        $this->lifetime = $cacheTtl > 0 ? (float) $cacheTtl : INF;
        $this->wait = min(self::WAIT_SECONDS, $this->lifetime);
        $this->warned = new WarningLedger();
    }

    /**
     * The rules to evaluate with, loaded first when they are due. Null when there are none.
     */
    public function current(): ?RuleSet
    {
        $isDue = self::now() >= $this->due;

        // Without rules, another process can end the wait by saving some.
        if ($isDue === false && ($this->rules !== null || $this->cacheFailed === true)) {
            return $this->rules;
        }

        $task = self::task();

        // The logger or the cache can evaluate a flag during a load. It gets what there is, since the load can't go on
        // until it has returned.
        if (isset($this->loading[$task]) === true) {
            return $this->rules;
        }

        try {
            $this->beginLoad($task);
            $this->load($isDue);
        } finally {
            unset($this->loading[$task]);
        }

        return $this->rules;
    }

    /**
     * Why the last load failed, or null if it didn't.
     */
    public function lastError(): ?\Throwable
    {
        return $this->error;
    }

    /**
     * Load the rules from the API now.
     *
     * @throws \Throwable when that fails, or when the rules could not be saved for other processes
     */
    public function refresh(): void
    {
        $task = self::task();

        if (isset($this->loading[$task]) === true) {
            throw new FetchRulesException("refreshRules() can't be called by the cache or the logger while the rules are being loaded");
        }

        try {
            $this->beginLoad($task);
            $this->cacheFailed = false;
            $this->log('info', 'Refreshing rules from API');
            $error = $this->askApi(true);
        } finally {
            unset($this->loading[$task]);
        }

        if ($error !== null) {
            throw $error;
        }
    }

    /**
     * Other fibers use the old rules while this load runs. Without any, they load by themselves. If the load never ends,
     * because its fiber is not resumed, one of them loads the rules after the time of a wait.
     */
    private function beginLoad(string $task): void
    {
        $this->loading[$task] = true;

        if ($this->rules !== null) {
            $this->due = max($this->due, self::now() + $this->wait);
        }
    }

    /**
     * Use the rules in the cache if they are good, or else ask the API, unless it is not due or a wait is in the way.
     */
    private function load(bool $isDue): void
    {
        if ($isDue === true) {
            $this->cacheFailed = false;
        }

        $wait = $this->readWait();

        if ($this->useSavedRules() === true || $isDue === false) {
            return;
        }

        if ($wait === null) {
            $this->askApi(false);

            return;
        }

        // The process whose load failed has logged it.
        [$secondsLeft, $reason] = $wait;
        $this->due = self::now() + $secondsLeft;
        $this->error = new FetchRulesException($reason);
    }

    /**
     * @return \Throwable|null what went wrong: with the load, or with saving the rules
     */
    private function askApi(bool $isRefresh): ?\Throwable
    {
        $this->log('info', 'Fetching rules from API');
        $number = ++$this->asked;
        $askedAt = microtime(true);
        $entryBefore = $this->entryTime;

        try {
            $response = $this->apiClient->getRules();
            $rules = $this->ruleSet($response->getFlags(), $response->getIdentifierHash(), $askedAt);
        } catch (\Throwable $error) {
            if ($isRefresh === true) {
                $this->refreshFailedAt = $askedAt;
            }

            // Another fiber can have asked later and got its answer already. Then there is nothing to wait for.
            if ($isRefresh === true || $number > $this->answered) {
                $this->startWait($error);
            }

            $this->logFailedLoad($error);

            return $error;
        }

        if ($number < $this->answered) {
            return null;
        }

        $this->answered = $number;
        $this->replacedEntryTime = $entryBefore;
        $this->useRules($rules, $this->lifetime);

        // A process that asked later can have saved its rules already. Those are newer, so they stay.
        if ($this->cacheFailed === false && $this->useSavedRules() === true) {
            return null;
        }

        $this->replacedEntryTime = $this->entryTime;

        // Only what this release can use is saved, with the marker beside the flags it belongs to.
        $entry = [
            'version' => $response->getVersion(),
            'flags' => array_map(static fn (Flag $flag): array => $flag->jsonSerialize(), $rules->flags),
            self::ASKED_AT => $askedAt,
        ];

        if ($rules->identifierHash !== null) {
            $entry['identifier_hash'] = $rules->identifierHash->jsonSerialize();
        }

        $error = $this->save($this->rulesKey, $entry);

        if ($error === null) {
            $this->entryTime = $askedAt;
            $this->log('info', 'Rules cached successfully', ['flag_count' => count($rules->flags), 'ttl' => $this->cacheTtl]);
        }

        return $error;
    }

    /**
     * After a failed load, keep the rules there are and have no evaluation ask again for a while.
     */
    private function startWait(\Throwable $error): void
    {
        // Another process can have saved newer rules while this load ran.
        if ($this->cacheFailed === false && $this->useSavedRules() === true) {
            return;
        }

        $this->error = $error;
        $this->due = self::now() + $this->wait;
        $this->save($this->waitKey, [
            'until' => microtime(true) + $this->wait,
            'refresh_failed_at' => $this->refreshFailedAt,
            'error' => self::reason($error),
        ]);
    }

    private function logFailedLoad(\Throwable $error): void
    {
        $served = $this->rules === null ? 'falling back to configured defaults' : 'keeping the old rules';
        $cause = $error->getPrevious();
        $reason = self::reason($error) . ($cause === null ? '' : ': ' . self::reason($cause));
        $this->log('warning', "Failed to load rules, {$served}: {$reason}", ['error' => $error->getMessage()]);
    }

    private function useRules(RuleSet $rules, float $secondsLeft): void
    {
        $this->rules = $rules;
        $this->due = self::now() + $secondsLeft;
        $this->error = null;
        $this->refreshFailedAt = null;
    }

    /**
     * Take the rules in the cache, if they are newer than those in memory.
     *
     * @return bool whether they are good. If not, they are the old rules, for as long as the API has no others.
     */
    private function useSavedRules(): bool
    {
        $entry = $this->read($this->rulesKey);

        if (is_array($entry['flags'] ?? null) === false) {
            return false;
        }

        $this->entryTime = self::time($entry[self::ASKED_AT] ?? null);

        // A time that makes no sense counts as long ago. Two servers can differ by a little, but a time further ahead means
        // that a clock was set back, and the rules could seem new for years.
        $askedAt = isset($entry[self::ASKED_AT]) === true ? $this->entryTime ?? 0.0 : null;

        if ($askedAt !== null && $askedAt > microtime(true) + $this->wait) {
            $askedAt = 0.0;
        }

        if ($this->rules !== null && ($askedAt ?? 0.0) <= ($this->rules->askedAt ?? 0.0)) {
            return false;
        }

        if ($this->rules !== null && $this->entryTime !== null && $this->entryTime === $this->replacedEntryTime) {
            return false;
        }

        $this->log('debug', 'Loading rules from cache');

        try {
            $identifierHash = IdentifierHash::fromMarker($entry['identifier_hash'] ?? null);
            $rules = $this->ruleSet($this->parseFlags($entry['flags']), $identifierHash, $askedAt);
        } catch (\Throwable $error) {
            $this->reportCacheFailure('read', $error);

            return false;
        }

        $secondsLeft = $this->secondsLeft($askedAt);

        if ($secondsLeft > 0) {
            $this->useRules($rules, $secondsLeft);

            return true;
        }

        $this->rules = $rules;

        return false;
    }

    /**
     * For how long rules from the cache are good. Not at all when they are past the TTL, or when a refresh failed after
     * they were asked for.
     */
    private function secondsLeft(?float $askedAt): float
    {
        if ($this->refreshFailedAt !== null && ($askedAt ?? 0.0) <= $this->refreshFailedAt) {
            return 0.0;
        }

        // An app can put a rules file in the cache itself. It doesn't say how old it is, and counts as new.
        if ($askedAt === null) {
            return $this->lifetime;
        }

        return $this->cacheTtl - max(0.0, microtime(true) - $askedAt);
    }

    /**
     * What an earlier load that failed left in the cache.
     *
     * @return array{float, string}|null the seconds that are left of its wait, and why it failed
     */
    private function readWait(): ?array
    {
        $entry = $this->read($this->waitKey);
        $now = microtime(true);
        $refreshFailedAt = self::time($entry['refresh_failed_at'] ?? null);

        // A time in the future means that the clock was set back.
        if ($refreshFailedAt !== null && $refreshFailedAt <= $now) {
            $this->refreshFailedAt = max($refreshFailedAt, $this->refreshFailedAt ?? 0.0);
        }

        $secondsLeft = (self::time($entry['until'] ?? null) ?? 0.0) - $now;

        // So does an end that is further away than any wait.
        if ($secondsLeft <= 0 || $secondsLeft > $this->wait) {
            return null;
        }

        $reason = $entry['error'] ?? null;

        return [$secondsLeft, is_string($reason) === true ? $reason : 'an earlier load failed'];
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function read(string $key): ?array
    {
        try {
            $entry = json_decode($this->cache->get($key) ?? '', true);
        } catch (\Throwable $error) {
            $this->reportCacheFailure('read', $error);

            return null;
        }

        return is_array($entry) === true ? $entry : null;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return \Throwable|null what went wrong
     */
    private function save(string $key, array $entry): ?\Throwable
    {
        $ttl = max(0, $this->cacheTtl);
        $keepFor = $ttl > PHP_INT_MAX - self::KEEP_SECONDS ? PHP_INT_MAX : $ttl + self::KEEP_SECONDS;

        try {
            $this->cache->set($key, json_encode($entry, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $keepFor);
        } catch (\Throwable $error) {
            $this->reportCacheFailure('write', $error);

            return $error;
        }

        return null;
    }

    private function reportCacheFailure(string $operation, \Throwable $error): void
    {
        if ($this->cacheFailed === true) {
            return;
        }

        $this->cacheFailed = true;
        $this->log('warning', "Failed to {$operation} the rules cache, going on without it: " . self::reason($error), [
            'error' => $error->getMessage(),
        ]);
    }

    /**
     * @param Flag[] $flags
     */
    private function ruleSet(array $flags, ?IdentifierHash $identifierHash, ?float $askedAt): RuleSet
    {
        if ($identifierHash !== null && $identifierHash->isUsable() === false && $this->warned->isFirst('identifier_hash') === true) {
            $this->log(
                'warning',
                "The rules hash their identifiers in a way this release can't read; context and segment rules will not match",
                ['algorithm' => $identifierHash->getAlgorithm()],
            );
        }

        return new RuleSet($this->usableFlags($flags), $identifierHash, $askedAt);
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

        foreach ($data as $flagData) {
            if (is_array($flagData) === false) {
                continue;
            }

            try {
                $flags[] = Flag::fromArray($flagData);
            } catch (\Exception $e) {
                $this->log('warning', 'Failed to parse flag', ['error' => $e->getMessage()]);
            }
        }

        return $flags;
    }

    /**
     * Drop the flags this SDK release can't use (an unrecognized or missing `type`, or no value to serve), and index
     * the others by key. The ones it drops are treated as though they weren't in the rules at all, so all() and single()
     * serve a default instead of a value this SDK can't interpret.
     *
     * Applied once per load, not per evaluation, so its cost and its log entries don't grow with the number of lookups.
     *
     * @param Flag[] $flags
     *
     * @return array<string, Flag>
     */
    private function usableFlags(array $flags): array
    {
        $usable = [];

        foreach ($flags as $flag) {
            if (in_array($flag->getType(), self::KNOWN_FLAG_TYPES, true) === false) {
                $this->log('warning', 'Skipping flag with unrecognized type; falling back to default', [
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
                $this->log('warning', 'Skipping flag with no value; falling back to default', [
                    'key' => $flag->getKey(),
                ]);

                continue;
            }

            $usable[$flag->getKey()] = $flag;
        }

        return $usable;
    }

    /**
     * Log, without letting a logger that throws get in the way of a load.
     *
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context = []): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (\Throwable) {
            // Nowhere left to report it
        }
    }

    private static function reason(\Throwable $error): string
    {
        return $error->getMessage() === '' ? $error::class : $error->getMessage();
    }

    /** The monotonic clock, in seconds. */
    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /** A time from the cache, or null when it makes no sense. */
    private static function time(mixed $value): ?float
    {
        return is_int($value) === true || (is_float($value) === true && is_finite($value) === true) ? (float) $value : null;
    }

    /** What is running now. A Swoole coroutine is not a Fiber. */
    private static function task(): string
    {
        foreach (['Swoole\Coroutine', 'OpenSwoole\Coroutine'] as $class) {
            $getId = [$class, 'getCid'];
            $id = class_exists($class, false) === true && is_callable($getId) === true ? $getId() : null;

            if (is_int($id) === true && $id > 0) {
                return "coroutine {$id}";
            }
        }

        $fiber = \Fiber::getCurrent();

        return $fiber === null ? 'main' : 'fiber ' . spl_object_id($fiber);
    }
}
