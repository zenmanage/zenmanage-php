<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Support;

use Closure;
use Zenmanage\Cache\CacheInterface;
use Zenmanage\Cache\InMemoryCache;

/** A cache in memory that records what is asked of it, and does what a test wants before it answers, such as throw. */
final class FaultyCache implements CacheInterface
{
    /** Runs before each operation, with its name and the key. */
    public ?Closure $before = null;

    /** @var list<string> each operation with its key, such as `get zenmanage_php_rules_v1` */
    public array $calls = [];

    /** @var array<string, int|null> the last lifetime given for each key */
    public array $lifetimes = [];

    private InMemoryCache $storage;

    public function __construct()
    {
        $this->storage = new InMemoryCache();
    }

    /** From now on, these operations throw. */
    public function failOn(string ...$operations): void
    {
        $this->before = static function (string $operation) use ($operations): void {
            if (in_array($operation, $operations, true) === true) {
                throw new \RuntimeException("cache {$operation} failed");
            }
        };
    }

    public function get(string $key): ?string
    {
        $this->run('get', $key);

        return $this->storage->get($key);
    }

    public function set(string $key, string $value, ?int $ttl = null): void
    {
        $this->run('set', $key);
        $this->lifetimes[$key] = $ttl;
        $this->storage->set($key, $value, $ttl);
    }

    public function has(string $key): bool
    {
        $this->run('has', $key);

        return $this->storage->has($key);
    }

    public function delete(string $key): void
    {
        $this->run('delete', $key);
        $this->storage->delete($key);
    }

    public function clear(): void
    {
        $this->run('clear', '');
        $this->storage->clear();
    }

    private function run(string $operation, string $key): void
    {
        $this->calls[] = trim("{$operation} {$key}");

        if ($this->before !== null) {
            ($this->before)($operation, $key);
        }
    }
}
