<?php

declare(strict_types=1);

// Isolated cryptography and fake-transport tests; no database or network.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../src/autoload.php';
putenv('JWT_SECRET=synthetic-notification-test-secret-0123456789');
putenv('RESEND_API_KEY');

$passed = 0;
$failures = [];
function check(bool $condition, string $label): void
{
    global $passed, $failures;
    if ($condition) {
        $passed++;
    } else {
        $failures[] = $label;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}
function throws(callable $fn): bool
{
    try {
        $fn();
        return false;
    } catch (Throwable) {
        return true;
    }
}

require __DIR__ . '/notification-unit-regressions.php';
printf("Notification tests: %d passed, %d failed\n", $passed, count($failures));
exit($failures === [] ? 0 : 1);
