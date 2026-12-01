<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || $argc !== 2) { exit(1); }
require __DIR__ . '/../src/Core/Cache.php';
$cache = new App\Core\Cache($argv[1]);
$cache->remember('concurrent', static function (): string {
    echo "ready\n";
    fflush(STDOUT);
    if (trim((string) fgets(STDIN)) !== 'continue') throw new RuntimeException('Synchronization failed.');
    return 'stale';
});
