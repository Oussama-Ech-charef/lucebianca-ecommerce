<?php

require_once __DIR__ . '/../src/Core/Cache.php';

use App\Core\Cache;

$dir = __DIR__ . '/.cache-maintenance-' . bin2hex(random_bytes(8));
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

try {
    $cache = new Cache($dir, 300, 10);
    $badFile = $dir . '/corrupt.cache';
    file_put_contents($badFile, 'invalid cache entry');
    $cache->set('first', ['answer' => 42]);
    $check(is_file($badFile), 'A write below the limit must not sweep the directory.');
    $check($cache->get('first') === ['answer' => 42], 'Stored values must round-trip.');
    $cache->set('first', 'replacement');
    $check($cache->get('first') === 'replacement', 'Replacing an entry must work.');
    $malformed = $dir . '/' . hash('sha256', 'malformed') . '.cache';
    set_error_handler(static function (int $severity, string $message): never { throw new ErrorException($message, 0, $severity); });
    try {
        foreach ([[], ['value' => 'x'], ['expires_at' => time() + 60], ['expires_at' => 'invalid', 'value' => 'x']] as $entry) {
            file_put_contents($malformed, serialize($entry));
            $check($cache->get('malformed') === null, 'Malformed entries must be treated as cache misses.');
        }
    } finally {
        restore_error_handler();
        unlink($malformed);
    }
    $expired = $dir . '/' . hash('sha256', 'expired') . '.cache';
    file_put_contents($expired, serialize(['value' => 'stale', 'expires_at' => time() - 1]));
    $check($cache->get('expired') === null && !is_file($expired), 'Expired values must be rejected and removed.');
    for ($i = 0; $i < 11; $i++) {
        $cache->set('key-' . $i, $i);
    }
    $files = glob($dir . '/*.cache') ?: [];
    $check(count($files) <= 10, 'Maintenance must enforce the configured entry limit.');
    $check(!is_file($badFile), 'Maintenance must remove corrupt entries.');
    $cache->set('oversized', str_repeat('x', 2_000_001));
    $check($cache->get('oversized') === null, 'Oversized entries must not be cached.');
    $check((glob($dir . '/.cache-*') ?: []) === [], 'Temporary write files must not remain.');
    $old = $cache->remember('racing', static function () use ($cache) {
        $cache->clear();
        return 'old-result';
    });
    $check($old === 'old-result', 'An in-flight caller can finish with its snapshot.');
    $check($cache->get('racing') === null, 'A pre-invalidation result must not repopulate cache.');
    $check($cache->remember('racing', static fn () => 'new-result') === 'new-result', 'New generation can be populated.');
    $check($cache->get('racing') === 'new-result', 'New generation is cached.');
    $worker = proc_open([PHP_BINARY, __DIR__ . '/cache-generation-worker.php', $dir],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($worker)) throw new RuntimeException('Could not start cache worker.');
    try {
        stream_set_timeout($pipes[1], 10);
        $check(trim((string) fgets($pipes[1])) === 'ready', 'Worker must start its in-flight fill.');
        $cache->clear();
        fwrite($pipes[0], "continue\n"); fclose($pipes[0]);
        $diagnostic = stream_get_contents($pipes[2]); fclose($pipes[2]);
        fclose($pipes[1]);
        $status = proc_close($worker); $worker = null;
        $check($status === 0, 'Cache worker must finish: ' . $diagnostic);
        $check($cache->get('concurrent') === null, 'Another process must not write an invalidated result.');
    } finally {
        if (is_resource($worker)) {
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            proc_terminate($worker); proc_close($worker);
        }
    }
    echo "Cache maintenance: {$checks} checks passed.\n";
} finally {
    foreach (glob($dir . '/*') ?: [] as $file) {
        if (is_file($file)) unlink($file);
    }
    foreach (glob($dir . '/.cache-*') ?: [] as $file) {
        if (is_file($file)) unlink($file);
    }
    if (is_file($dir . '/.generation.lock')) unlink($dir . '/.generation.lock');
    if (is_dir($dir)) rmdir($dir);
}
