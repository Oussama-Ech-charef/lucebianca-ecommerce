<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/autoload.php';

foreach ([[], new stdClass(), true, false, 0, 1.2] as $value) {
    $errors = App\Core\Validator::validate(['field' => $value], ['field' => ['string']]);
    if (!isset($errors['field'])) {
        throw new RuntimeException('Non-string value was not rejected.');
    }
}
foreach ([null, '', '0', 'École', 'العربية'] as $value) {
    $errors = App\Core\Validator::validate(['field' => $value], ['field' => ['string']]);
    if ($errors !== []) {
        throw new RuntimeException('A nullable string was rejected.');
    }
}
foreach ([[str_repeat('é', 100), 'max_chars', 100, true],
          [str_repeat('é', 101), 'max_chars', 100, false],
          [str_repeat('é', 32767), 'max_bytes', 65535, true],
          [str_repeat('é', 32768), 'max_bytes', 65535, false]] as [$value, $rule, $limit, $accepted]) {
    $errors = App\Core\Validator::validate(['field' => $value], ['field' => [[$rule, $limit]]]);
    if (($errors === []) !== $accepted) throw new RuntimeException('Storage length boundary mismatch.');
}
echo "Request string type and storage-length validation passed 15 cases.\n";
