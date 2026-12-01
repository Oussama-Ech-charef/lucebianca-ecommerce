<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/autoload.php';

$service = new App\Services\GoogleOAuthService();
$invalid = ['', 'not-a-jwt', 'a.b', 'a.b.c.d', 'a.b!.c', str_repeat('a', 16385) . '.b.c'];
foreach ($invalid as $index => $token) {
    try {
        $service->verifyIdToken($token);
        fwrite(STDERR, "Invalid Google token case {$index} was accepted.\n");
        exit(1);
    } catch (App\Core\InvalidCredentialsException) {
        // Expected before any provider request.
    }
}
printf("Google token admission: %d invalid cases rejected locally.\n", count($invalid));
