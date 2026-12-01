<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/autoload.php';

$rule = ['password' => [['max_bytes', App\Core\Validator::BCRYPT_MAX_PASSWORD_BYTES]]];
foreach ([[str_repeat('a', 71), true], [str_repeat('a', 72), true], [str_repeat('a', 73), false],
          [str_repeat('é', 36), true], [str_repeat('é', 37), false]] as [$value, $accepted]) {
    $errors = App\Core\Validator::validate(['password' => $value], $rule);
    if (($errors === []) !== $accepted) throw new RuntimeException('Password byte boundary mismatch.');
}
// Legacy logins still use password_verify and are not rejected solely on length.
$prefix = str_repeat('a', 72);
$legacyHash = password_hash($prefix, PASSWORD_BCRYPT);
if (!password_verify($prefix . 'legacy-suffix', $legacyHash)) {
    throw new RuntimeException('Legacy bcrypt compatibility probe failed.');
}
echo "Password creation byte boundaries and legacy bcrypt verification passed.\n";
