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

        if (!is_array($data) || !isset($data['expires_at']) || !is_int($data['expires_at'])
            || !array_key_exists('value', $data)) {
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
            // Reads enforce TTL. Only scan and deserialize entries when the
            // directory exceeds its entry budget; this keeps ordinary writes
            // from repeatedly loading every cached value.
            $files = glob($this->cacheDir . '/*.cache');
            if ($files !== false && count($files) > $this->maxEntries) {
                $this->sweep();
            }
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
        $lock = $this->generationLock(LOCK_EX);
        if ($lock === null) {
            throw new \RuntimeException('Cache invalidation lock is unavailable.');
        }
        try {
            // Change the generation before removing entries. An in-flight
            // miss using the previous generation must not repopulate them.
            rewind($lock);
            $generation = bin2hex(random_bytes(16));
            if (!ftruncate($lock, 0) || fwrite($lock, $generation) !== strlen($generation) || !fflush($lock)) {
                throw new \RuntimeException('Cache invalidation marker could not be written.');
            }
            foreach (glob($this->cacheDir . '/*.cache') ?: [] as $file) {
                @unlink($file);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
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

        $lock = $this->generationLock(LOCK_SH);
        if ($lock === null) return $callback();
        try {
            rewind($lock);
            $generation = stream_get_contents($lock);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $value = $callback();
        $lock = $this->generationLock(LOCK_SH);
        if ($lock === null) return $value;
        try {
            rewind($lock);
            $current = stream_get_contents($lock);
            if ($generation !== false && $current === $generation) $this->set($key, $value, $ttl);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $value;
    }

    /** @return resource|null */
    private function generationLock(int $mode)
    {
        $handle = @fopen($this->cacheDir . '/.generation.lock', 'c+');
        if ($handle === false) return null;
        if (!flock($handle, $mode)) { fclose($handle); return null; }
        return $handle;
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
