<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Support;

use Psr\SimpleCache\CacheInterface;

/** A PSR-16 store in memory that can report failures, and that deletes the way Laravel's stores do when a test asks. */
final class FakePsr16Store implements CacheInterface
{
    /** @var array<string, mixed> */
    public array $entries = [];

    /** @var array<string, \DateInterval|int|null> the last lifetime given for each key */
    public array $lifetimes = [];

    /** Writes and deletions are not done, and return false. */
    public bool $refuses = false;

    /** What every call throws, or null when the store works. */
    public ?\Throwable $error = null;

    /** Deleting what isn't there returns false. */
    public bool $deletesLikeLaravel = false;

    public function get(string $key, mixed $default = null): mixed
    {
        $this->throwError();

        return $this->entries[$key] ?? $default;
    }

    public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool
    {
        $this->throwError();

        if ($this->refuses === true) {
            return false;
        }

        $this->entries[$key] = $value;
        $this->lifetimes[$key] = $ttl;

        return true;
    }

    public function delete(string $key): bool
    {
        $this->throwError();
        $wasThere = $this->has($key);

        if ($this->refuses === true) {
            return false;
        }

        unset($this->entries[$key]);

        return $wasThere === true || $this->deletesLikeLaravel === false;
    }

    public function clear(): bool
    {
        throw new \LogicException("The SDK must not clear the app's store.");
    }

    /**
     * @param iterable<string> $keys
     *
     * @return iterable<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        throw new \LogicException('Not used by the SDK.');
    }

    /**
     * @param iterable<string, mixed> $values
     */
    public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool
    {
        throw new \LogicException('Not used by the SDK.');
    }

    /**
     * @param iterable<string> $keys
     */
    public function deleteMultiple(iterable $keys): bool
    {
        throw new \LogicException('Not used by the SDK.');
    }

    public function has(string $key): bool
    {
        $this->throwError();

        return isset($this->entries[$key]);
    }

    private function throwError(): void
    {
        if ($this->error !== null) {
            throw $this->error;
        }
    }
}
