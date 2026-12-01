<?php

declare(strict_types=1);

/**
 * Private invoice download regressions (P01).
 *
 * Verifies the HTTP boundary (owner/guest-token authorization, 404 privacy),
 * response headers, the real TCPDF document, Unicode content, multipage
 * numbering and repeat-download cost against the isolated API test database.
 */
if (PHP_SAPI !== 'cli' || !defined('LB_API_TEST_RUNNER')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/invoice-pdf-inspector.php';

(static function () use ($pdo, $dbName, $envFile, $repoRoot): void {
    $GLOBALS['lastRaw'] = '[invoice fixture omitted]';

    if (preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', $dbName) !== 1
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
        throw new RuntimeException('Invoice checks require the isolated API database.');
    }
    require_once $repoRoot . '/api/src/autoload.php';
    App\Core\Env::load((string) $envFile);
    if (App\Core\Env::get('APP_ENV') !== 'testing'
        || App\Core\Env::get('DB_NAME') !== $dbName
        || App\Core\Env::get('RESEND_API_KEY', '') !== '') {
        throw new RuntimeException('Invoice checks refuse a non-test environment.');
    }

    $fetchInvoice = static function (
        int $orderId,
        string $query = '',
        array $headers = []
    ): array {
        [$status, $responseHeaders] = httpRequest(
            'GET',
            "/api/orders/{$orderId}/invoice.pdf{$query}",
            null,
            $headers,
            true
        );
        $body = (string) ($GLOBALS['lastRaw'] ?? '');
        $GLOBALS['lastRaw'] = '[invoice body omitted]';

        return [$status, $responseHeaders, $body];
    };
    $header = static function (array $headers, string $name): string {
        return (string) ($headers[strtolower($name)] ?? '');
    };

    $repo = new App\Repositories\OrderRepository();
    $orderIds = [];
    $userIds = [];

    try {
        $marker = bin2hex(random_bytes(8));
        $variantId = (int) $pdo->query('SELECT id FROM product_variants ORDER BY id LIMIT 1')->fetchColumn();
        check($variantId > 0, 'Invoice fixture: seeded product variant exists');

        $insertUser = $pdo->prepare(
            "INSERT INTO users (name, email, password_hash) VALUES ('Invoice fixture', ?, ?)"
        );
        $insertUser->execute(['invoice-owner-' . $marker . '@example.test', password_hash('SyntheticInvoicePassword', PASSWORD_DEFAULT)]);
        $ownerId = (int) $pdo->lastInsertId();
        $userIds[] = $ownerId;
        $insertUser->execute(['invoice-other-' . $marker . '@example.test', password_hash('SyntheticInvoicePassword', PASSWORD_DEFAULT)]);
        $otherId = (int) $pdo->lastInsertId();
        $userIds[] = $otherId;

        $ownerHeaders = ['Authorization' => 'Bearer ' . App\Core\Auth::issue($ownerId, 'user', 3600, null, 0)];
        $otherHeaders = ['Authorization' => 'Bearer ' . App\Core\Auth::issue($otherId, 'user', 3600, null, 0)];

        $ownerOrder = $repo->insertOrder([
            'total_amount' => '246.90',
            'subtotal_amount' => '246.90',
            'shipping_cost' => '0.00',
            'shipping_address' => '12 Rue des Écoles, شارع محمد الخامس، إقامة النخيل، الطابق الثالث، شقة 12',
            'city' => 'Casablanca',
            'postal_code' => '20250',
            'customer_name' => 'ليلى بنعلي محمد الأمين الزهراء',
            'phone' => '+212 600-000000',
            'email' => 'invoice-owner-' . $marker . '@example.test',
            'payment_method' => 'whatsapp',
            'lookup_token' => 'owner-lookup-' . $marker,
        ], $ownerId);
        $orderIds[] = $ownerOrder;
        $repo->insertItem($ownerOrder, $variantId, 2, '123.45');

        $guestLookupToken = 'guest-lookup-' . $marker;
        $guestOrder = $repo->insertOrder([
            'total_amount' => '2222.10',
            'subtotal_amount' => '2222.10',
            'shipping_cost' => '0.00',
            'shipping_address' => '12 Rue des Écoles, شارع محمد الخامس، إقامة النخيل، الطابق الثالث، شقة 12',
            'city' => 'Casablanca',
            'postal_code' => '20250',
            'customer_name' => 'ليلى بنعلي محمد الأمين الزهراء',
            'phone' => '+212 600-000000',
            'email' => 'invoice-guest-' . $marker . '@example.test',
            'payment_method' => 'whatsapp',
            'lookup_token' => $guestLookupToken,
        ], null);
        $orderIds[] = $guestOrder;
        for ($index = 1; $index <= 18; $index++) {
            $repo->insertItem($guestOrder, $variantId, $index, '123.45');
        }

        // --- Authorization boundary ----------------------------------------
        [$status, $headers, $ownerPdf] = $fetchInvoice($ownerOrder, '', $ownerHeaders);
        check($status === 200 && str_starts_with($ownerPdf, '%PDF-'), 'Invoice HTTP: owner receives a PDF');
        check(
            $header($headers, 'content-type') === 'application/pdf',
            'Invoice HTTP: content type is application/pdf'
        );
        check(
            str_contains(
                $header($headers, 'content-disposition'),
                'attachment; filename="luce-bianca-order-' . $ownerOrder . '.pdf"'
            ),
            'Invoice HTTP: attachment filename identifies the order'
        );
        $cacheControl = strtolower($header($headers, 'cache-control'));
        check(
            str_contains($cacheControl, 'private')
            && str_contains($cacheControl, 'no-store')
            && str_contains($cacheControl, 'max-age=0'),
            'Invoice HTTP: response is private and never cached'
        );
        check(
            $header($headers, 'x-content-type-options') === 'nosniff',
            'Invoice HTTP: MIME sniffing is disabled'
        );
        check(
            $header($headers, 'content-length') === (string) strlen($ownerPdf),
            'Invoice HTTP: content length matches the actual PDF body'
        );

        [$status, $headers, $guestPdf] = $fetchInvoice(
            $guestOrder,
            '?token=' . rawurlencode($guestLookupToken)
        );
        check(
            $status === 200 && str_starts_with($guestPdf, '%PDF-'),
            'Invoice HTTP: the correct guest lookup token receives the PDF'
        );
        [$status] = $fetchInvoice($guestOrder);
        check($status === 404, 'Invoice HTTP: a guest order without its token is a 404');
        [$status] = $fetchInvoice($guestOrder, '?token=' . rawurlencode($guestLookupToken . 'x'));
        check($status === 404, 'Invoice HTTP: a wrong guest lookup token is a 404');
        [$status] = $fetchInvoice($guestOrder, '', $otherHeaders);
        check($status === 404, 'Invoice HTTP: another customer cannot read a guest order');
        [$status] = $fetchInvoice($ownerOrder);
        check($status === 404, 'Invoice HTTP: an owned order without credentials is a 404');
        [$status] = $fetchInvoice($ownerOrder, '', $otherHeaders);
        check($status === 404, 'Invoice HTTP: another customer cannot read an owned order');
        [$status] = $fetchInvoice($ownerOrder, '?token=' . rawurlencode('owner-lookup-' . $marker . 'x'));
        check($status === 404, 'Invoice HTTP: a wrong fallback token cannot open an owned order');
        [$status, , $guestDirect] = $fetchInvoice(
            $guestOrder,
            '?token=' . rawurlencode($guestLookupToken),
            $otherHeaders
        );
        check(
            $status === 200 && str_starts_with($guestDirect, '%PDF-'),
            'Invoice HTTP: a valid guest token remains sufficient with an unrelated bearer present'
        );
        [$status] = $fetchInvoice(0, '', $ownerHeaders);
        check($status === 404, 'Invoice HTTP: a non-positive order id is a 404');

        // --- Rendered document ---------------------------------------------
        $ownerText = InvoicePdfInspector::text($ownerPdf);
        check(InvoicePdfInspector::pageCount($ownerPdf) === 1, 'Invoice HTTP: a one-line order fits on one page');
        check(InvoicePdfInspector::hasFont($ownerPdf, 'DejaVuSans'), 'Invoice HTTP: Unicode body font is embedded');
        check(InvoicePdfInspector::hasToUnicode($ownerPdf), 'Invoice HTTP: embedded fonts provide Unicode extraction maps');
        check(
            InvoicePdfInspector::imageDimensions($ownerPdf) === ['width' => 256, 'height' => 189],
            'Invoice HTTP: prepared brand logo is embedded'
        );
        check(str_contains($ownerText, 'DELIVERY INVOICE'), 'Invoice HTTP: document heading is present');
        check(
            str_contains($ownerText, 'INVOICE  LB-' . str_pad((string) $ownerOrder, 6, '0', STR_PAD_LEFT)),
            'Invoice HTTP: invoice number matches the order'
        );
        check(str_contains($ownerText, 'Test Tee'), 'Invoice HTTP: purchased product snapshot is printed');
        check(str_contains($ownerText, 'GRAND TOTAL'), 'Invoice HTTP: totals block is present');
        check(str_contains($ownerText, '246.90 MAD'), 'Invoice HTTP: order total is printed');
        check(str_contains($ownerText, '12 Rue des Écoles'), 'Invoice HTTP: accented address copy survives the API');
        check(
            preg_match('/\p{Arabic}/u', $ownerText) === 1
            && preg_match('/[\x{FE70}-\x{FEFF}]/u', $ownerText) === 1,
            'Invoice HTTP: Arabic address and name are shaped, not dropped'
        );
        check(
            !str_contains($ownerText, 'owner-lookup-' . $marker)
            && !str_contains($ownerText, 'invoice-owner-' . $marker . '@example.test'),
            'Invoice HTTP: private lookup token and customer email are not printed'
        );

        $guestText = InvoicePdfInspector::text($guestPdf);
        $guestPages = InvoicePdfInspector::pageCount($guestPdf);
        check($guestPages >= 2, 'Invoice HTTP: an eighteen-line order paginates');
        check(
            str_contains($guestText, 'PAGE 1 / ' . $guestPages)
            && str_contains($guestText, "PAGE {$guestPages} / {$guestPages}"),
            'Invoice HTTP: every guest invoice page is numbered'
        );
        check(str_contains($guestText, '2,222.10 MAD'), 'Invoice HTTP: multipage grand total is printed once');
        check(
            !str_contains($guestText, $guestLookupToken),
            'Invoice HTTP: guest lookup token is never echoed into the PDF'
        );

        // --- Repeat downloads stay within the request budget ----------------
        $timings = [];
        $repeatText = '';
        $repeatPages = 0;
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $started = microtime(true);
            [$status, , $repeatPdf] = $fetchInvoice($ownerOrder, '', $ownerHeaders);
            $timings[] = microtime(true) - $started;
            if ($attempt === 0) {
                $repeatText = InvoicePdfInspector::text($repeatPdf);
                $repeatPages = InvoicePdfInspector::pageCount($repeatPdf);
            }
        }
        check(
            $status === 200 && $repeatText === $ownerText && $repeatPages === 1,
            'Invoice HTTP: repeated downloads return the same document content'
        );
        check(
            max($timings) < 5.0,
            'Invoice HTTP: every repeated download completes within the request timeout'
        );
    } finally {
        foreach ($orderIds as $orderId) {
            $pdo->prepare('DELETE FROM checkout_requests WHERE order_id = ?')->execute([$orderId]);
            $pdo->prepare('DELETE FROM order_items WHERE order_id = ?')->execute([$orderId]);
            $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$orderId]);
        }
        foreach ($userIds as $userId) {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        }
        $GLOBALS['lastRaw'] = '[invoice fixture omitted]';
    }
})();
