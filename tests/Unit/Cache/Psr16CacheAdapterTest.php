<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Cache;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zenmanage\Cache\Psr16CacheAdapter;
use Zenmanage\Exception\CacheException;
use Zenmanage\Tests\Support\FakePsr16Store;

final class Psr16CacheAdapterTest extends TestCase
{
    private FakePsr16Store $store;

    private Psr16CacheAdapter $cache;

    protected function setUp(): void
    {
        $this->store = new FakePsr16Store();
        $this->cache = new Psr16CacheAdapter($this->store);
    }

    public function testStoresTheValueAsItIsWithItsLifetime(): void
    {
        $this->cache->set('key', '{"a": 1}', 60);

        $this->assertSame(['key' => '{"a": 1}'], $this->store->entries);
        $this->assertSame(['key' => 60], $this->store->lifetimes);
        $this->assertSame('{"a": 1}', $this->cache->get('key'));
        $this->assertTrue($this->cache->has('key'));
    }

    public function testPassesOnThatThereIsNoLifetime(): void
    {
        $this->cache->set('key', 'value');

        $this->assertSame(['key' => null], $this->store->lifetimes);
    }

    public function testAMissingValueIsNull(): void
    {
        $this->assertNull($this->cache->get('key'));
        $this->assertFalse($this->cache->has('key'));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function valuesThatAreNotText(): array
    {
        return ['null' => [null], 'false' => [false], 'number' => [5], 'array' => [['flags' => []]], 'object' => [new \stdClass()]];
    }

    #[DataProvider('valuesThatAreNotText')]
    public function testAValueThatIsNotTextCountsAsMissing(mixed $value): void
    {
        $this->store->entries['key'] = $value;

        $this->assertNull($this->cache->get('key'));
        $this->assertFalse($this->cache->has('key'));
    }

    public function testAFailedWriteThrows(): void
    {
        $this->store->refuses = true;

        $this->expectException(CacheException::class);
        $this->expectExceptionMessage('failed to save the key: app_key');
        (new Psr16CacheAdapter($this->store, 'app_'))->set('key', 'value', 60);
    }

    public function testAFailedDeletionThrows(): void
    {
        $this->cache->set('key', 'value', 60);
        $this->store->refuses = true;

        $this->expectException(CacheException::class);
        $this->expectExceptionMessage('failed to delete the key: key');
        $this->cache->delete('key');
    }

    public function testDeletingWhatIsNotThereIsNoFailure(): void
    {
        $this->store->deletesLikeLaravel = true;
        $this->cache->set('key', 'value', 60);

        $this->cache->delete('key');
        $this->cache->delete('key');

        $this->assertSame([], $this->store->entries);
    }

    public function testPassesOnWhatTheStoreThrows(): void
    {
        $this->store->error = new \RuntimeException('Connection refused');

        foreach (
            [
                fn () => $this->cache->get('key'),
                fn () => $this->cache->set('key', 'value', 60),
                fn () => $this->cache->has('key'),
                fn () => $this->cache->delete('key'),
                fn () => $this->cache->clear(),
            ] as $call
        ) {
            try {
                $call();
                $this->fail('The error of the store was swallowed.');
            } catch (\RuntimeException $error) {
                $this->assertSame($this->store->error, $error);
            }
        }
    }

    /** The store itself throws when it is cleared. */
    public function testClearDeletesOnlyWhatWasReadOrWritten(): void
    {
        $this->store->deletesLikeLaravel = true;
        $this->store->entries = ['read' => 'a', 'app' => 'b'];
        $this->cache->get('read');
        $this->cache->get('missing');
        $this->cache->set('written', 'c', 60);
        $this->cache->set('12', 'd', 60);

        $this->cache->clear();

        $this->assertSame(['app' => 'b'], $this->store->entries);
    }

    public function testThePrefixGoesInFrontOfEveryKey(): void
    {
        $cache = new Psr16CacheAdapter($this->store, 'app_');
        $this->store->entries = ['key' => 'of the app'];

        $this->assertNull($cache->get('key'));
        $cache->set('key', 'value', 60);
        $this->assertSame('value', $this->store->get('app_key'));
        $this->assertTrue($cache->has('key'));

        $cache->delete('key');
        $this->assertFalse($cache->has('key'));
        $cache->set('key', 'value', 60);
        $cache->clear();
        $this->assertSame(['key' => 'of the app'], $this->store->entries);
    }
}
