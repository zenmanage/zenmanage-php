<?php

declare(strict_types=1);

namespace Zenmanage\Cache;

use Psr\SimpleCache\CacheInterface as Psr16CacheInterface;
use Zenmanage\Exception\CacheException;

/**
 * Keeps the rules in any PSR-16 store, such as Symfony's or Laravel's cache, so that several servers can share them in
 * a Redis.
 *
 * What the store throws is passed on, and a write it reports as failed throws too. The SDK then goes on without the
 * cache. PSR-16 has no time limits, so set one on the connection of the store.
 */
final class Psr16CacheAdapter implements CacheInterface
{
    /** @var array<string, true> the keys that were used, without the prefix */
    private array $usedKeys = [];

    /**
     * @param string $keyPrefix goes in front of every key. PSR-16 doesn't allow any of {}()/\@: in a key, and a store
     *                          may refuse keys of more than 64 characters. Those of the SDK have up to 44.
     */
    public function __construct(
        private readonly Psr16CacheInterface $store,
        private readonly string $keyPrefix = '',
    ) {
    }

    /**
     * Retrieve a value. One that is not text is not from the SDK, and counts as missing.
     */
    public function get(string $key): ?string
    {
        $this->usedKeys[$key] = true;
        $value = $this->store->get($this->keyPrefix . $key);

        return is_string($value) === true ? $value : null;
    }

    /**
     * @param int|null $ttl Time to live in seconds, null for the default of the store
     *
     * @throws CacheException when the store reports that it didn't save the value
     */
    public function set(string $key, string $value, ?int $ttl = null): void
    {
        $this->usedKeys[$key] = true;

        if ($this->store->set($this->keyPrefix . $key, $value, $ttl) === false) {
            throw new CacheException("The cache store failed to save the key: {$this->keyPrefix}{$key}");
        }
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /**
     * @throws CacheException when the store reports a failure and still has the value
     */
    public function delete(string $key): void
    {
        $this->usedKeys[$key] = true;

        // Laravel's stores also return false when there was nothing to delete
        if ($this->store->delete($this->keyPrefix . $key) === false && $this->store->has($this->keyPrefix . $key) === true) {
            throw new CacheException("The cache store failed to delete the key: {$this->keyPrefix}{$key}");
        }
    }

    /**
     * Delete the entries that were read or written through this object. The app's other entries stay, because the store
     * itself is never cleared.
     *
     * @throws CacheException when the store reports a failure and still has an entry
     */
    public function clear(): void
    {
        foreach (array_keys($this->usedKeys) as $key) {
            // PHP turns a key such as "12" into a number
            $this->delete((string) $key);
        }
    }
}
