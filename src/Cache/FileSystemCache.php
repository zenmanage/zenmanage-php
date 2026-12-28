<?php

declare(strict_types=1);

namespace Zenmanage\Cache;

use Zenmanage\Exception\CacheException;

/**
 * File-based cache implementation with TTL support.
 */
final class FileSystemCache implements CacheInterface
{
    private const FILE_EXTENSION = '.cache';
    private const CREATE_ATTEMPTS = 5;

    public function __construct(
        private readonly string $cacheDirectory,
    ) {
        $this->ensureDirectoryExists();
    }

    public function get(string $key): ?string
    {
        $filePath = $this->getFilePath($key);

        if (file_exists($filePath) === false) {
            return null;
        }

        $content = @file_get_contents($filePath);

        if ($content === false) {
            return null;
        }

        $data = @json_decode($content, true);

        if (
            is_array($data) === false
            || isset($data['value']) === false
            || is_string($data['value']) === false
            || array_key_exists('expires', $data) === false
        ) {
            return null;
        }

        // Check if expired
        if ($data['expires'] !== null && $data['expires'] < time()) {
            @unlink($filePath);

            return null;
        }

        return $data['value'];
    }

    public function set(string $key, string $value, ?int $ttl = null): void
    {
        $expires = $ttl !== null ? time() + $ttl : null;

        $data = [
            'value' => $value,
            'expires' => $expires,
        ];

        $filePath = $this->getFilePath($key);
        $content = json_encode($data);

        if ($content === false) {
            throw new CacheException("Failed to encode cache data for key: {$key}");
        }

        // Written next to the file and then renamed, so that a process that reads at the same moment gets the old value
        // or the new one, never half of it, and a full disk doesn't cost the old one.
        $newPath = $this->cacheDirectory . '/' . md5($key) . '.' . bin2hex(random_bytes(6)) . self::FILE_EXTENSION;
        $this->copyAccess($filePath, $newPath);
        $isWritten = @file_put_contents($newPath, $content) === strlen($content);

        if ($isWritten === true && @rename($newPath, $filePath) === true) {
            return;
        }

        @unlink($newPath);

        // Windows doesn't replace a file that another process has open, so it is written in place.
        if ($isWritten === false || @file_put_contents($filePath, $content, LOCK_EX) === false) {
            throw new CacheException("Failed to write cache file: {$filePath}");
        }
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    public function delete(string $key): void
    {
        $filePath = $this->getFilePath($key);

        if (file_exists($filePath) === true) {
            @unlink($filePath);
        }
    }

    public function clear(): void
    {
        $files = glob($this->cacheDirectory . '/*' . self::FILE_EXTENSION);

        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            @unlink($file);
        }
    }

    /**
     * Make an empty file that the same users can read and write as this one, as far as this process may do that. A site
     * and its command line can run as different users.
     */
    private function copyAccess(string $filePath, string $newPath): void
    {
        clearstatcache(true, $filePath);
        $file = @stat($filePath);

        if ($file === false || @touch($newPath) === false) {
            return;
        }

        @chown($newPath, $file['uid']);
        @chgrp($newPath, $file['gid']);
        @chmod($newPath, $file['mode'] & 0777);
    }

    private function getFilePath(string $key): string
    {
        $hash = md5($key);

        return $this->cacheDirectory . '/' . $hash . self::FILE_EXTENSION;
    }

    private function ensureDirectoryExists(): void
    {
        // mkdir() also fails when another process creates the directory, or one above it, at the same moment
        for ($attempt = 0; $attempt < self::CREATE_ATTEMPTS && is_dir($this->cacheDirectory) === false; $attempt++) {
            try {
                @mkdir($this->cacheDirectory, 0755, true);
            } catch (\Throwable) {
                // The app's error handler can throw for a warning, even one that is silenced
            }
        }

        if (is_dir($this->cacheDirectory) === false) {
            throw new CacheException("Failed to create cache directory: {$this->cacheDirectory}");
        }

        if (is_writable($this->cacheDirectory) === false) {
            throw new CacheException("Cache directory is not writable: {$this->cacheDirectory}");
        }
    }
}
