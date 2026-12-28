<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Cache;

use PHPUnit\Framework\TestCase;
use Zenmanage\Cache\FileSystemCache;
use Zenmanage\Exception\CacheException;
use Zenmanage\Tests\Support\Clock;
use Zenmanage\Tests\Support\Files;

final class FileSystemCacheTest extends TestCase
{
    private string $directory;

    private FileSystemCache $cache;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/zenmanage-test-' . bin2hex(random_bytes(6));
        $this->cache = new FileSystemCache($this->directory);
    }

    protected function tearDown(): void
    {
        Clock::restart();
        Files::$renameFails = false;
        Files::$diskIsFull = false;
        Files::$createdByAnotherProcess = null;
        array_map('unlink', $this->files());
        rmdir($this->directory);
    }

    public function testKeepsAValueUntilItIsReplacedOrDeleted(): void
    {
        $this->assertNull($this->cache->get('key'));
        $this->cache->set('key', 'one');
        $this->assertSame('one', (new FileSystemCache($this->directory))->get('key'));
        $this->cache->set('key', 'two');
        $this->assertSame('two', $this->cache->get('key'));
        $this->assertTrue($this->cache->has('key'));
        $this->cache->delete('key');
        $this->assertFalse($this->cache->has('key'));
    }

    public function testForgetsAValueAfterItsLifetime(): void
    {
        Clock::stop();
        $this->cache->set('key', 'value', 10);
        Clock::advance(10);
        $this->assertSame('value', $this->cache->get('key'));
        Clock::advance(1);
        $this->assertNull($this->cache->get('key'));
        $this->assertSame([], $this->files());
    }

    /** What a process that has just opened the file reads while another one replaces it. */
    public function testAReaderNeverSeesHalfAFile(): void
    {
        $this->cache->set('key', str_repeat('old', 100_000));
        $file = $this->files()[0];
        $before = file_get_contents($file);
        $reader = fopen($file, 'r');
        $this->assertIsResource($reader);
        $this->assertSame('{"value"', fread($reader, 8));

        $this->cache->set('key', 'new');

        $this->assertSame($before, '{"value"' . stream_get_contents($reader));
        fclose($reader);
        $this->assertSame('new', $this->cache->get('key'));
        $this->assertCount(1, $this->files(), 'a temporary file was left behind');
    }

    /** On Windows a file can't be replaced while another process reads it. It is then written in place, as before. */
    public function testAFileThatCannotBeReplacedIsWrittenInPlace(): void
    {
        $this->cache->set('key', 'old');
        Files::$renameFails = true;
        $this->cache->set('key', 'new');

        $this->assertSame('new', $this->cache->get('key'));
        $this->assertCount(1, $this->files(), 'a temporary file was left behind');
    }

    /** One user can run the site and another the command line, and both read the file. */
    public function testAFileKeepsItsPermissions(): void
    {
        $this->cache->set('key', 'old');
        $file = $this->files()[0];
        $this->assertSame(0666 & ~umask(), self::permissions($file), 'a new file');

        chmod($file, 0664);
        $mask = umask(0077);

        try {
            $this->cache->set('key', 'new');
        } finally {
            umask($mask);
        }

        $this->assertSame('new', $this->cache->get('key'));
        $this->assertSame(0664, self::permissions($file));
    }

    /** Someone can have closed the file to other users of the server, and the new one is written beside it. */
    public function testANewFileIsAsPrivateAsTheOldOneBeforeAnythingIsInIt(): void
    {
        $this->cache->set('key', 'old');
        chmod($this->files()[0], 0600);

        $this->cache->set('key', 'new');

        $this->assertSame(0600, Files::$permissionsBeforeContent);
        $this->assertSame(0600, self::permissions($this->files()[0]));
        $this->assertSame('new', $this->cache->get('key'));
    }

    public function testSaysWhenItCannotWrite(): void
    {
        $this->cache->set('key', 'old');
        rename($this->directory, "{$this->directory}-gone");

        try {
            $this->cache->set('key', 'new');
            $this->fail('set() did not throw although there is no directory.');
        } catch (CacheException $error) {
            $this->assertStringContainsString('Failed to write cache file', $error->getMessage());
        } finally {
            rename("{$this->directory}-gone", $this->directory);
        }

        $this->assertSame('old', $this->cache->get('key'));
    }

    public function testAFullDiskDoesNotCostTheOldValue(): void
    {
        $this->cache->set('key', 'old');
        Files::$diskIsFull = true;

        try {
            $this->cache->set('key', 'new');
            $this->fail('set() did not throw although the disk is full.');
        } catch (CacheException $error) {
            $this->assertStringContainsString('Failed to write cache file', $error->getMessage());
        }

        $this->assertSame('old', $this->cache->get('key'));
        $this->assertCount(1, $this->files(), 'a temporary file was left behind');
    }

    public function testAnotherProcessCanCreateTheDirectoryFirst(): void
    {
        $directory = "{$this->directory}/cache";
        Files::$createdByAnotherProcess = $directory;

        try {
            $cache = new FileSystemCache($directory);
            $cache->set('key', 'value');
            $this->assertSame('value', $cache->get('key'));
            $cache->clear();
        } finally {
            rmdir($directory);
        }
    }

    public function testAnotherProcessCanCreateADirectoryAboveItFirst(): void
    {
        $parent = "{$this->directory}/parent";
        Files::$createdByAnotherProcess = $parent;

        try {
            new FileSystemCache("{$parent}/cache");
            $this->assertDirectoryExists("{$parent}/cache");
            rmdir("{$parent}/cache");
        } finally {
            rmdir($parent);
        }
    }

    public function testAnErrorHandlerThatThrowsDoesNotStopItFromTryingAgain(): void
    {
        $directory = "{$this->directory}/cache";
        Files::$createdByAnotherProcess = $directory;
        set_error_handler(static fn (int $level, string $message) => throw new \ErrorException($message, 0, $level));

        try {
            new FileSystemCache($directory);
            $this->assertDirectoryExists($directory);
        } finally {
            restore_error_handler();
            rmdir($directory);
        }
    }

    public function testSaysWhenItCannotCreateTheDirectory(): void
    {
        $this->cache->set('key', 'value');
        $file = $this->files()[0];

        $this->expectException(CacheException::class);
        $this->expectExceptionMessage("Failed to create cache directory: {$file}/cache");

        new FileSystemCache("{$file}/cache");
    }

    public function testClearRemovesEverythingItWrote(): void
    {
        $this->cache->set('one', '1');
        $this->cache->set('two', '2');
        $this->cache->clear();
        $this->assertSame([], $this->files());
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        $files = glob("{$this->directory}/*");

        return $files === false ? [] : $files;
    }

    private static function permissions(string $file): int
    {
        clearstatcache();

        return fileperms($file) & 0777;
    }
}
