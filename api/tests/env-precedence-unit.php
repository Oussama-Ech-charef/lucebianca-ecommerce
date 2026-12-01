<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/autoload.php';

$fixture = tempnam(sys_get_temp_dir(), 'lb-env-');
if ($fixture === false) throw new RuntimeException('Cannot create environment fixture.');
$key = 'LB_TEST_ENV_PRECEDENCE';
try {
    if (file_put_contents($fixture, $key . "=fixture-value\n") === false) {
        throw new RuntimeException('Cannot write environment fixture.');
    }
    putenv($key);
    App\Core\Env::load($fixture);
    if (App\Core\Env::get($key) !== 'fixture-value') throw new RuntimeException('File value missing.');
    putenv($key . '=process-value');
    if (App\Core\Env::get($key) !== 'process-value') throw new RuntimeException('Process value must override file.');
    putenv($key . '=');
    if (App\Core\Env::get($key) !== '') throw new RuntimeException('Explicit empty process value must override file.');
    putenv($key);
    if (App\Core\Env::get($key) !== 'fixture-value') throw new RuntimeException('File value must return after removal.');
    if (App\Core\Env::get('LB_TEST_ENV_UNKNOWN', 'fallback') !== 'fallback') throw new RuntimeException('Fallback mismatch.');
    echo "Environment file, process override, empty override and fallback precedence passed.\n";
} finally {
    putenv($key);
    unlink($fixture);
}
