<?php

declare(strict_types=1);

/**
 * Invoice PDF rendering regressions (P01).
 *
 * These checks do not need a database or HTTP server. They pin the properties
 * the old hand-built PDF writer could not provide: real font metrics for
 * wrapping, Unicode/Arabic shaping through embedded fonts, a valid PDF
 * structure, bounded multipage output, and a prepared logo asset.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/invoice-pdf-inspector.php';

// A compressed PDF stream may end in CR; it is data, not part of the
// following LF stream delimiter. Exercise both LF and CRLF delimiters.
$streamText = mb_convert_encoding('INSPECTOR CHECK', 'UTF-16BE', 'UTF-8');
$compressed = '';
for ($padding = 0; $padding < 256; $padding++) {
    $candidate = gzcompress('BT [(' . $streamText . ')] TJ ET %' . chr($padding));
    if (is_string($candidate) && substr($candidate, -1) === "\r") {
        $compressed = $candidate;
        break;
    }
}
check($compressed !== '', 'Invoice inspector fixture: compressed data ends in CR');
foreach (["\n", "\r\n"] as $delimiter) {
    $syntheticPdf = "stream\n" . $compressed . $delimiter . 'endstream';
    check(
        str_contains(InvoicePdfInspector::text($syntheticPdf), 'INSPECTOR CHECK'),
        'Invoice inspector: retains a compressed CR byte before the ' . ($delimiter === "\n" ? 'LF' : 'CRLF') . ' delimiter'
    );
}

use App\Models\Order;
use App\Services\InvoicePdfRenderer;
use App\Services\InvoiceTextWrapper;

// --- Text wrapper: metric-driven, Unicode-safe wrapping --------------------
$measureCharacters = static function (
    string $text,
    string $font = '',
    string $style = '',
    float $size = 0.0
): float {
    return mb_strlen($text, 'UTF-8') * 5.0;
};
$wrapper = new InvoiceTextWrapper($measureCharacters);

check(
    $wrapper->wrap('one two three', 60.0) === ['one two', 'three'],
    'Invoice wrapper: breaks at a word boundary using measured width'
);
check(
    $wrapper->wrap('one two three', 500.0) === ['one two three'],
    'Invoice wrapper: keeps copy on one line when it fits'
);
check(
    $wrapper->wrap("First line\n\nSecond line", 500.0) === ['First line', '', 'Second line'],
    'Invoice wrapper: preserves explicit newlines and blank lines'
);
check(
    $wrapper->wrap("  alpha\t beta  ", 500.0) === ['alpha beta'],
    'Invoice wrapper: normalises ordinary whitespace'
);
check(
    $wrapper->wrap("alpha\u{00A0}beta", 500.0) === ['alpha beta'],
    'Invoice wrapper: normalises non-breaking spaces without corrupting UTF-8'
);
check(
    $wrapper->wrap(str_repeat('x', 20), 50.0) === [str_repeat('x', 10), str_repeat('x', 10)],
    'Invoice wrapper: hard-breaks an unbroken token at the available width'
);
$longIdentifier = str_repeat('AB12-', 30);
$longIdentifierLines = $wrapper->wrap($longIdentifier, 50.0);
$longIdentifierWidths = array_map(
    static fn (string $line): int => mb_strlen($line, 'UTF-8') * 5,
    $longIdentifierLines
);
check(
    strlen($longIdentifier) === 150
    && implode('', $longIdentifierLines) === $longIdentifier
    && max($longIdentifierWidths) <= 50,
    'Invoice wrapper: a permitted 150-character unbroken identifier never exceeds its field'
);
check(
    $wrapper->wrap('Intro ' . str_repeat('Z', 15), 50.0) === ['Intro', str_repeat('Z', 10), 'ZZZZZ'],
    'Invoice wrapper: an overlong token starts cleanly on the next line'
);
check(
    $wrapper->wrap('', 100.0) === [''],
    'Invoice wrapper: empty values stay one empty line'
);
check(
    $wrapper->wrap('unbounded value', 0.0) === ['unbounded value'],
    'Invoice wrapper: non-positive width cannot loop forever'
);

$unicodeCopy = 'Caftan brodé — قطعة فاخرة من المغرب';
check(
    $wrapper->wrap($unicodeCopy, 10_000.0) === [$unicodeCopy],
    'Invoice wrapper: French accents and Arabic text survive wrapping unchanged'
);

$measureClusters = static function (
    string $text,
    string $font = '',
    string $style = '',
    float $size = 0.0
): float {
    if (preg_match_all('/\X/u', $text, $matches) === false) {
        return 0.0;
    }

    return count($matches[0]) * 5.0;
};
$graphemeWrapper = new InvoiceTextWrapper($measureClusters);
$combiningValue = "a\u{0301}b\u{0301}c\u{0301}d\u{0301}e\u{0301}";
$graphemeLines = $graphemeWrapper->wrap($combiningValue, 12.0);
$graphemeSafe = implode('', $graphemeLines) === $combiningValue;
foreach ($graphemeLines as $graphemeLine) {
    if (preg_match('/^\p{M}/u', $graphemeLine) === 1) {
        $graphemeSafe = false;
    }
}
check(
    count($graphemeLines) === 3 && $graphemeSafe,
    'Invoice wrapper: hard breaks never detach combining marks from their base'
);

// --- Prepared logo asset (RGB, no alpha for GD-less TCPDF) -----------------
$logoPath = __DIR__ . '/../resources/invoice-logo.png';
$logoBytes = is_file($logoPath) ? (string) file_get_contents($logoPath) : '';
$logoInfo = $logoBytes === '' ? false : @getimagesize($logoPath);
$pngColorType = strlen($logoBytes) > 25 ? ord($logoBytes[25]) : -1;
$pngChunks = [];
$pngOffset = 8;
while ($pngOffset + 12 <= strlen($logoBytes)) {
    $chunkLength = unpack('N', substr($logoBytes, $pngOffset, 4));
    $chunkLength = is_array($chunkLength) ? (int) $chunkLength[1] : -1;
    if ($chunkLength < 0 || $pngOffset + 12 + $chunkLength > strlen($logoBytes)) {
        break;
    }
    $pngChunks[] = substr($logoBytes, $pngOffset + 4, 4);
    $pngOffset += 12 + $chunkLength;
}
check(
    is_array($logoInfo)
    && $logoInfo[0] === 256
    && $logoInfo[1] === 189
    && ($logoInfo['mime'] ?? '') === 'image/png',
    'Invoice logo: prepared asset is a 256x189 PNG'
);
check(
    $pngColorType === 2 && !in_array('tRNS', $pngChunks, true),
    'Invoice logo: asset is flattened RGB (TCPDF without GD cannot read alpha)'
);

// --- Multipage Unicode invoice --------------------------------------------
$items = [];
for ($index = 1; $index <= 18; $index++) {
    $items[] = [
        'product_name' => 'Caftan brodé numéro ' . $index
            . ' — قطعة فاخرة بتطريز يدوي تقليدي من المغرب — '
            . str_repeat('ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', 4),
        'size' => 'Taille ' . $index,
        'color' => $index % 2 === 0 ? 'أبيض' : 'Bleu ciel',
        'quantity' => $index,
        'price_at_purchase' => '123.45',
    ];
}

$order = new Order(
    id: 987654,
    userId: null,
    status: 'processing',
    totalAmount: '2222.10',
    shippingAddress: '12 Rue des Écoles, شارع محمد الخامس، إقامة النخيل، الطابق الثالث، شقة 12',
    city: 'Casablanca',
    postalCode: '20250',
    customerName: 'ليلى بنعلي محمد الأمين الزهراء',
    phone: '+212 600-000000',
    email: 'layla@example.test',
    paymentMethod: 'whatsapp',
    paymentStatus: 'pending',
    createdAt: '2026-10-25 12:34:56',
    lookupToken: 'lookup-token-must-never-be-printed',
    items: $items,
    subtotalAmount: '2222.10',
    shippingCost: '0.00',
    discountAmount: '0.00'
);

$renderer = new InvoicePdfRenderer();
$started = microtime(true);
$pdf = $renderer->render($order, [
    'store_email' => 'bonjour@lucebianca.test',
    'store_phone' => '+212 600-000000',
]);
$renderSeconds = microtime(true) - $started;

check(str_starts_with($pdf, '%PDF-'), 'Invoice PDF: output has a PDF header');
check(strlen($pdf) > 20_000, 'Invoice PDF: output contains a complete document');
check(InvoicePdfInspector::pageCount($pdf) >= 3, 'Invoice PDF: long item lists paginate');
check(InvoicePdfInspector::hasFont($pdf, 'DejaVuSans'), 'Invoice PDF: embeds DejaVu Sans');
check(InvoicePdfInspector::hasFont($pdf, 'DejaVuSans-Bold'), 'Invoice PDF: embeds DejaVu Sans Bold');
check(InvoicePdfInspector::hasFont($pdf, 'DejaVuSerif-Bold'), 'Invoice PDF: embeds DejaVu Serif Bold for display copy');
check(InvoicePdfInspector::hasToUnicode($pdf), 'Invoice PDF: fonts carry ToUnicode maps for extraction');
check(
    InvoicePdfInspector::imageDimensions($pdf) === ['width' => 256, 'height' => 189],
    'Invoice PDF: embeds the prepared logo at its native dimensions'
);

$text = InvoicePdfInspector::text($pdf);
$pages = InvoicePdfInspector::pageCount($pdf);
check(str_contains($text, 'DELIVERY INVOICE'), 'Invoice PDF: header remains present');
check(str_contains($text, 'INVOICE  LB-987654'), 'Invoice PDF: invoice number is rendered');
check(str_contains($text, 'DELIVERY TO'), 'Invoice PDF: delivery block remains present');
check(str_contains($text, 'ORDER STATUS'), 'Invoice PDF: order status block remains present');
check(str_contains($text, 'Processing'), 'Invoice PDF: human-readable status is rendered');
check(str_contains($text, 'PAYMENT METHOD WhatsApp order'), 'Invoice PDF: payment method is rendered');
check(str_contains($text, 'PRODUCT'), 'Invoice PDF: column headings remain present');
check(str_contains($text, 'VARIANT'), 'Invoice PDF: variant column remains present');
check(str_contains($text, 'UNIT PRICE'), 'Invoice PDF: unit-price column remains present');
check(str_contains($text, 'GRAND TOTAL'), 'Invoice PDF: grand total is rendered');
check(str_contains($text, '2,222.10 MAD'), 'Invoice PDF: grand-total amount is rendered');
check(str_contains($text, 'Thank you for shopping with Luce Bianca.'), 'Invoice PDF: footer remains present');
check(str_contains($text, 'bonjour@lucebianca.test'), 'Invoice PDF: store contact is rendered');
check(
    str_contains($text, 'PAGE 1 / ' . $pages) && str_contains($text, "PAGE {$pages} / {$pages}"),
    'Invoice PDF: every page carries its page number and page count'
);
check(str_contains($text, 'Caftan brodé'), 'Invoice PDF: French accented copy is preserved');
check(str_contains($text, 'Écoles'), 'Invoice PDF: accented address copy is preserved');
check(
    preg_match('/\p{Arabic}/u', $text) === 1,
    'Invoice PDF: Arabic script survives rendering and extraction'
);
check(
    preg_match('/[\x{FE70}-\x{FEFF}]/u', $text) === 1,
    'Invoice PDF: Arabic is shaped into contextual presentation forms'
);
check(
    !str_contains($text, 'lookup-token-must-never-be-printed')
    && !str_contains($text, 'layla@example.test'),
    'Invoice PDF: private lookup token and customer email are never printed'
);
check($renderSeconds < 5.0, 'Invoice PDF: rendering stays within the download budget');

$warmStarted = microtime(true);
$secondPdf = (new InvoicePdfRenderer())->render($order, [
    'store_email' => 'bonjour@lucebianca.test',
    'store_phone' => '+212 600-000000',
]);
$warmSeconds = microtime(true) - $warmStarted;
check(
    InvoicePdfInspector::text($secondPdf) === $text
    && InvoicePdfInspector::pageCount($secondPdf) === $pages,
    'Invoice PDF: rendering is deterministic for the same order'
);
check($warmSeconds < 5.0, 'Invoice PDF: repeat rendering stays within the download budget');

// --- Grand-total sizing keeps the amount clear of the label ---------------
$sizingPdf = new \TCPDF('P', 'pt', 'A4', true, 'UTF-8', false);
$grandTotalSize = new ReflectionMethod(InvoicePdfRenderer::class, 'grandTotalSize');
$labelWidth = (float) $sizingPdf->GetStringWidth('GRAND TOTAL', 'dejavusans', 'B', 9.0);
foreach (['2,222.10 MAD', '1,234,567.89 MAD', '99,999,999.99 MAD'] as $amount) {
    $size = (float) $grandTotalSize->invoke($renderer, $sizingPdf, 'GRAND TOTAL', $amount);
    $amountWidth = (float) $sizingPdf->GetStringWidth($amount, 'dejavuserif', 'B', $size);
    check(
        $size >= 8.0 && $size <= 14.0 && $labelWidth + 12.0 + $amountWidth <= 182.0,
        'Invoice PDF: grand-total sizing keeps "' . $amount . '" clear of the label'
    );
}

// --- Empty order / empty contact still produces a usable invoice -----------
$emptyOrder = new Order(
    id: 7,
    userId: null,
    status: 'pending',
    totalAmount: '0.00',
    shippingAddress: 'Synthetic address',
    city: 'Synthetic city',
    postalCode: '00000',
    customerName: 'Synthetic customer',
    phone: '0600000000',
    email: null,
    paymentMethod: 'cod',
    paymentStatus: 'pending',
    createdAt: '2026-10-25 00:00:00',
    items: [],
    subtotalAmount: '0.00',
    shippingCost: '0.00',
    discountAmount: '0.00'
);
$emptyPdf = $renderer->render($emptyOrder);
$emptyText = InvoicePdfInspector::text($emptyPdf);
check(InvoicePdfInspector::pageCount($emptyPdf) === 1, 'Invoice PDF: an empty order still renders one page');
check(str_contains($emptyText, 'GRAND TOTAL') && str_contains($emptyText, '0.00 MAD'), 'Invoice PDF: an empty order still shows totals');
check(str_contains($emptyText, 'Thank you for shopping with Luce Bianca.'), 'Invoice PDF: an empty order still shows the footer');
