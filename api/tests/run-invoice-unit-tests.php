<?php

declare(strict_types=1);

// Run the invoice checks without a database or the general suite's log writes.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../src/autoload.php';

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

require __DIR__ . '/invoice-unit-regressions.php';
if ($failures !== [] && isset($pdf)) {
    fwrite(STDERR, 'Detected image dimensions: ' . json_encode(InvoicePdfInspector::imageDimensions($pdf)) . "\n");
    if (preg_match_all('~/Subtype\s*/Image[^\r\n]*~', $pdf, $matches)) {
        foreach ($matches[0] as $match) fwrite(STDERR, substr($match, 0, 500) . "\n");
    }
}
printf("Invoice tests: %d passed, %d failed\n", $passed, count($failures));
exit($failures === [] ? 0 : 1);
