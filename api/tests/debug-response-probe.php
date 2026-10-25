<?php

declare(strict_types=1);

// A CLI-only fixture exercises the real exception handler with synthetic data.
if (PHP_SAPI !== 'cli' || !isset($argv[1], $argv[2]) || !is_file($argv[1])) {
    http_response_code(404);
    exit(1);
}
require __DIR__ . '/../src/autoload.php';
App\Core\Env::load($argv[1]);
$directory = (new ReflectionClass(App\Core\ErrorLogger::class))->getProperty('directory');
$directory->setValue(null, $argv[2]);
require __DIR__ . '/../bootstrap.php';
throw new RuntimeException('Synthetic internal error for diagnostic regression.');
