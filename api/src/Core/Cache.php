<?php

namespace App\Core;

/**
 * Cache — simple file-based cache for frequently accessed data.
 *
 * Reduces database load by caching expensive queries (product listings,
 * category trees, etc.). Uses TTL-based expiration.
 */
final class Cache
{
    private string $cacheDir;
    private int $defaultTtl;
    private int $maxEntries;
    private const MAX_ENTRY_BYTES = 2_000_000;

    public function __construct(?string $cacheDir = null, int $defaultTtl = 300, int $maxEntries = 1000)
    {
        $this->cacheDir = $cacheDir ?? __DIR__ . '/../../storage/cache';
        $this->defaultTtl = max(1, min(86400, $defaultTtl));
        $this->maxEntries = max(10, min(10000, $maxEntries));

        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0755, true) && !is_dir($this->cacheDir)) {
            throw new \RuntimeException('Cache directory is unavailable.');
        }
    }

    /**
     * Get cached value by key.
     *
     * @return mixed|null Cached value or null if expired/missing
     */
    public function get(string $key)
    {
        $file = $this->getFilePath($key);

        if (!is_file($file) || (($size = @filesize($file)) === false) || $size <= 0 || $size > self::MAX_ENTRY_BYTES) {
            return null;
        }

        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $data = @unserialize($raw, [
            'allowed_classes' => [\App\Models\Product::class],
        ]);

        if ($data === false || !is_array($data)) {
            return null;
        }

        // Check expiration
        if ($data['expires_at'] < time()) {
            @unlink($file);
            return null;
        }

        return $data['value'];
    }

    /**
     * Set cache value with optional TTL.
     *
     * @param string $key Cache key
     * @param mixed $value Value to cache
     * @param int|null $ttl Time to live in seconds (null = default)
     */
    public function set(string $key, $value, ?int $ttl = null): void
    {
        $ttl = max(1, min(86400, $ttl ?? $this->defaultTtl));
        $file = $this->getFilePath($key);

        $data = [
            'value' => $value,
            'expires_at' => time() + $ttl,
        ];

        $payload = serialize($data);
        if (strlen($payload) > self::MAX_ENTRY_BYTES) {
            return;
        }
        $temporary = tempnam($this->cacheDir, '.cache-');
        if ($temporary === false) {
            return;
        }
        try {
            if (file_put_contents($temporary, $payload, LOCK_EX) === false) {
                return;
            }
            @chmod($temporary, 0600);
            // A temporary-file rename prevents readers from seeing a partial
            // serialization. On Windows a failed replacement degrades to a
            // cache miss, never to an application write failure.
            if (!@rename($temporary, $file)) {
                @unlink($file);
                if (!@rename($temporary, $file)) {
                    return;
                }
            }
            $temporary = null;
            $this->sweep();
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * Delete cached value.
     */
    public function delete(string $key): void
    {
        $file = $this->getFilePath($key);
        @unlink($file);
    }

    /**
     * Clear all cache.
     */
    public function clear(): void
    {
        $files = glob($this->cacheDir . '/*.cache');
        foreach ($files as $file) {
            @unlink($file);
        }
    }

    /** Remove expired/corrupt entries and keep disk usage bounded. */
    public function sweep(): void
    {
        $live = [];
        foreach (glob($this->cacheDir . '/*.cache') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $raw = @file_get_contents($file);
            $data = $raw === false ? false : @unserialize($raw, ['allowed_classes' => false]);
            if (!is_array($data) || !isset($data['expires_at']) || !is_int($data['expires_at']) || $data['expires_at'] < time()) {
                @unlink($file);
                continue;
            }
            $mtime = @filemtime($file);
            $live[$file] = $mtime === false ? 0 : $mtime;
        }
        if (count($live) <= $this->maxEntries) {
            return;
        }
        asort($live, SORT_NUMERIC);
        foreach (array_slice(array_keys($live), 0, count($live) - $this->maxEntries) as $file) {
            @unlink($file);
        }
    }

    /**
     * Get or set cached value (lazy evaluation).
     *
     * @param string $key Cache key
     * @param callable $callback Function to call if cache miss
     * @param int|null $ttl Time to live in seconds
     * @return mixed Cached or freshly computed value
     */
    public function remember(string $key, callable $callback, ?int $ttl = null)
    {
        $value = $this->get($key);

        if ($value !== null) {
            return $value;
        }

        $value = $callback();
        $this->set($key, $value, $ttl);

        return $value;
    }

    /**
     * Get cache file path for key.
     */
    private function getFilePath(string $key): string
    {
        $hash = hash('sha256', $key);
        return $this->cacheDir . '/' . $hash . '.cache';
    }
}
