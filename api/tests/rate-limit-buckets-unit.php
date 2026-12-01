<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/autoload.php';

$directory = __DIR__ . '/../../tmp/rate-buckets-' . bin2hex(random_bytes(12));
putenv('RATE_LIMIT_STORAGE_DIR=' . $directory);
$identifier = 'synthetic-client';
try {
    $contact = new App\Core\RateLimiter('contact', 3, 600);
    $newsletter = new App\Core\RateLimiter('newsletter', 3, 600);
    foreach ([$newsletter, $contact] as $limiter) {
        for ($i = 0; $i < 3; $i++) {
            if (!$limiter->attempt($identifier)) {
                throw new RuntimeException('Expected an independent allowed attempt.');
            }
        }
        if ($limiter->attempt($identifier) || $limiter->getRetryAfter($identifier) <= 0) {
            throw new RuntimeException('Expected the individual bucket to reject and report retry time.');
        }
    }
    echo "Contact and newsletter buckets remain independent and bounded.\n";
} finally {
    foreach (['contact', 'newsletter'] as $key) {
        $file = $directory . '/' . hash('sha256', $key . ':' . $identifier) . '.json';
        if (is_file($file)) unlink($file);
    }
    if (is_dir($directory)) rmdir($directory);
}
