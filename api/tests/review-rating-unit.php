<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/autoload.php';

$cases = [
    [1, true], [5, true], ['1', true], ['5', true],
    [0, false], [6, false], [4.9, false], [4.0, false],
    ['4.9', false], ['4.0', false], ['04', false],
    [true, false], [false, false], [null, false], [[], false],
    [new stdClass(), false], [str_repeat('9', 100), false],
];
foreach ($cases as $index => [$value, $expected]) {
    if (App\Core\Validator::nonNegativeIntegerBetween($value, 1, 5) !== $expected) {
        fwrite(STDERR, "Review rating case {$index} failed.\n");
        exit(1);
    }
}
printf("Review rating validation: %d cases passed.\n", count($cases));
