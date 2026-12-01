<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/autoload.php';

use App\Core\ValidationException;
use App\Services\ImageSortOrder;

if (ImageSortOrder::resolve(['0', '65535'], 2, 0) !== [0, 65535]
    || ImageSortOrder::resolve(null, 2, 5) !== [6, 7]) {
    throw new RuntimeException('Valid image sort orders did not survive unchanged.');
}
foreach ([[-1], [65536], [1.5], ['1.5'], [true], [[]], '5'] as $invalid) {
    try {
        ImageSortOrder::resolve($invalid, 1, 0);
        throw new RuntimeException('Invalid image sort order was accepted.');
    } catch (ValidationException) {
        // Expected before any provider operation.
    }
}
try {
    ImageSortOrder::resolve(null, 1, 65535);
    throw new RuntimeException('Overflowing default sort order was accepted.');
} catch (ValidationException) {
    // Expected.
}
echo "Image sort-order boundaries and defaults passed.\n";
