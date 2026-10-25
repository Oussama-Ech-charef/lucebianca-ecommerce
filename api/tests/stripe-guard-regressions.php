<?php

declare(strict_types=1);

/** Remote stock-release guards, using synthetic transport responses only. */
if (PHP_SAPI !== 'cli' || !defined('LB_API_TEST_RUNNER')) {
    http_response_code(404);
    exit;
}

(static function () use ($pdo, $dbName, $envFile, $repoRoot, $testCmiStoreKey, $testCmiHashKey, $testCmiClientId): void {
    $GLOBALS['lastRaw'] = '[Stripe guard response omitted]';
    if (preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', $dbName) !== 1
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
        throw new RuntimeException('Stripe guard tests require the isolated API database.');
    }
    require_once $repoRoot . '/api/src/autoload.php';
    App\Core\Env::load((string) $envFile);
    if (App\Core\Env::get('APP_ENV') !== 'testing' || App\Core\Env::get('DB_NAME') !== $dbName
        || App\Core\Env::get('STRIPE_SECRET_KEY') !== 'sk_test_synthetic_not_a_real_key'
        || App\Core\Env::get('STRIPE_WEBHOOK_SECRET') !== 'whsec_synthetic_test_fixture_only') {
        throw new RuntimeException('Stripe guard tests require synthetic credentials.');
    }

    $fixtures = [];
    $productId = 0;
    $newFixture = static function (string $amount = '25.00', bool $bound = true, bool $olderReconciliation = false) use ($pdo, &$fixtures, &$productId): array {
        if ($productId === 0) {
            $insert = $pdo->prepare("INSERT INTO products (name, slug, base_price, is_active) VALUES ('Stripe guard fixture', ?, '25.00', 1)");
            $insert->execute(['stripe-guard-' . bin2hex(random_bytes(8))]);
            $productId = (int) $pdo->lastInsertId();
        }
        $marker = bin2hex(random_bytes(8));
        $insert = $pdo->prepare("INSERT INTO product_variants (product_id, size, color, sku, stock_quantity) VALUES (?, 'M', ?, ?, 9)");
        $insert->execute([$productId, 'Guard-' . $marker, 'GUARD-' . $marker]);
        $variantId = (int) $pdo->lastInsertId();
        $insert = $pdo->prepare("INSERT INTO orders
            (status, total_amount, subtotal_amount, shipping_cost, shipping_address, city, postal_code, customer_name, phone, email, lookup_token, payment_method, payment_status, payment_tracking_version)
            VALUES ('pending', ?, ?, '0.00', 'Synthetic address', 'Test city', '00000', 'Stripe guard fixture', '0600000000', NULL, ?, 'card', 'pending', 1)");
        $insert->execute([$amount, $amount, bin2hex(random_bytes(32))]);
        $orderId = (int) $pdo->lastInsertId();
        $fixtures[] = $orderId;
        $insert = $pdo->prepare('INSERT INTO order_items (order_id, product_variant_id, quantity, price_at_purchase) VALUES (?, ?, 1, ?)');
        $insert->execute([$orderId, $variantId, $amount]);
        if ($olderReconciliation) {
            $oldReference = 'LB-' . $orderId . '-1700000000' . random_int(100000000, 999999999);
            $insert = $pdo->prepare("INSERT INTO payment_attempts
                (order_id, reference, amount, currency, provider, provider_reference, status, reconciliation_required, reconciliation_reason)
                VALUES (?, ?, ?, 'mad', 'stripe', ?, 'failed', 1, 'synthetic older payment requires review')");
            $insert->execute([$orderId, $oldReference, $amount, 'cs_test_old_guard_' . $marker]);
        }
        $reference = 'LB-' . $orderId . '-' . time() . random_int(100000000, 999999999);
        $sessionId = 'cs_test_guard_' . $marker;
        $insert = $pdo->prepare("INSERT INTO payment_attempts
            (order_id, reference, amount, currency, provider, provider_reference, status)
            VALUES (?, ?, ?, 'mad', 'stripe', ?, 'pending')");
        $insert->execute([$orderId, $reference, $amount, $bound ? $sessionId : null]);
        $session = [
            'id' => $sessionId, 'object' => 'checkout.session', 'mode' => 'payment', 'livemode' => false,
            'currency' => 'mad', 'amount_total' => App\Services\StripePaymentService::amountInCents($amount),
            'client_reference_id' => (string) $orderId,
            'metadata' => ['order_id' => (string) $orderId, 'attempt_reference' => $reference],
            'status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null,
            'expires_at' => time() + 3600, 'url' => 'https://checkout.stripe.com/c/pay/' . $sessionId,
        ];
        return ['id' => $orderId, 'variant' => $variantId, 'reference' => $reference, 'session' => $session];
    };
    $state = static function (array $fixture) use ($pdo): array {
        $query = $pdo->prepare('SELECT status, payment_status, inventory_released_at FROM orders WHERE id = ?');
        $query->execute([$fixture['id']]);
        $order = $query->fetch(PDO::FETCH_ASSOC);
        $query = $pdo->prepare('SELECT * FROM payment_attempts WHERE order_id = ? ORDER BY id');
        $query->execute([$fixture['id']]);
        $attempts = $query->fetchAll(PDO::FETCH_ASSOC);
        $query = $pdo->prepare('SELECT stock_quantity FROM product_variants WHERE id = ?');
        $query->execute([$fixture['variant']]);
        return ['order' => $order, 'attempts' => $attempts, 'attempt' => $attempts[array_key_last($attempts)], 'stock' => (int) $query->fetchColumn()];
    };
    $conflict = static function (callable $operation): bool {
        try {
            $operation();
            return false;
        } catch (App\Core\ConflictException) {
            return true;
        }
    };
    /** Every transport invocation records and rejects a held DB transaction. */
    $transport = static function (array &$calls, callable $respond): App\Services\StripePaymentService {
        return new App\Services\StripePaymentService(static function (string $method, string $path, array $params, ?string $key) use (&$calls, $respond): array {
            $insideTransaction = App\Core\Database::get()->inTransaction();
            $calls[] = ['method' => $method, 'path' => $path, 'key' => $key, 'inside_transaction' => $insideTransaction];
            if ($insideTransaction) {
                throw new RuntimeException('Synthetic provider transport called inside a database transaction.');
            }
            return $respond($method, $path, $params, $key);
        });
    };
    $outsideTransactions = static fn (array $calls): bool => !in_array(true, array_column($calls, 'inside_transaction'), true);

    try {
        $open = $newFixture();
        $calls = [];
        $stripe = $transport($calls, static function (string $method, string $path) use ($open): array {
            return $method === 'POST' && str_ends_with($path, '/expire')
                ? array_replace($open['session'], ['status' => 'expired']) : $open['session'];
        });
        $orders = new App\Services\OrderService($stripe);
        $orders->cancelOrder($open['id']);
        $cancelled = $state($open);
        check(count($calls) === 2 && $calls[0]['method'] === 'GET' && $calls[1]['method'] === 'POST'
            && str_ends_with($calls[1]['path'], '/expire') && $outsideTransactions($calls),
            'Stripe cancellation retrieves and expires its open session before acquiring database locks');
        check($cancelled['order']['status'] === 'cancelled' && $cancelled['order']['payment_status'] !== 'paid'
            && $cancelled['order']['inventory_released_at'] !== null && $cancelled['stock'] === 10
            && $cancelled['attempt']['status'] === 'cancelled',
            'Stripe cancellation restores inventory only after confirmed remote closure');
        $orders->cancelOrder($open['id']);
        check($state($open) === $cancelled && $outsideTransactions($calls), 'repeated Stripe cancellation leaves stock restored exactly once');

        $unavailable = $newFixture();
        $before = $state($unavailable);
        $unavailableCalls = [];
        $unavailableStripe = $transport($unavailableCalls, static function (): array {
            throw new RuntimeException('Synthetic provider unavailable.');
        });
        $unavailableOrders = new App\Services\OrderService($unavailableStripe);
        check($conflict(fn () => $unavailableOrders->cancelOrder($unavailable['id']))
            && $state($unavailable) === $before && count($unavailableCalls) === 1 && $outsideTransactions($unavailableCalls),
            'unavailable Stripe API prevents cancellation and preserves the entire stock reservation');

        $paid = $newFixture();
        $paidSession = array_replace($paid['session'], ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_guard_' . $paid['id']]);
        $paidCalls = [];
        $paidOrders = new App\Services\OrderService($transport($paidCalls, static fn (): array => $paidSession));
        $blockedPaid = $conflict(fn () => $paidOrders->cancelOrder($paid['id']));
        $paidState = $state($paid);
        check($blockedPaid && $paidState['order']['status'] !== 'cancelled' && $paidState['order']['payment_status'] === 'paid'
            && $paidState['stock'] === 9 && $paidState['order']['inventory_released_at'] === null
            && $paidState['attempt']['status'] === 'paid' && $paidState['attempt']['transaction_id'] === $paidSession['payment_intent']
            && count($paidCalls) === 1 && $outsideTransactions($paidCalls),
            'cancellation reconciles an already-paid Stripe session and rejects inventory release');

        $unbound = $newFixture('25.00', false);
        $unboundCalls = [];
        $unboundStripe = $transport($unboundCalls, static function (string $method, string $path) use ($unbound): array {
            return str_ends_with($path, '/expire')
                ? array_replace($unbound['session'], ['status' => 'expired']) : $unbound['session'];
        });
        (new App\Services\OrderService($unboundStripe))->cancelOrder($unbound['id']);
        $unboundState = $state($unbound);
        check(count($unboundCalls) === 2 && $unboundCalls[0]['method'] === 'POST'
            && $unboundCalls[0]['path'] === '/checkout/sessions'
            && $unboundCalls[0]['key'] === 'lb-checkout-' . $unbound['reference']
            && str_ends_with($unboundCalls[1]['path'], '/expire') && $outsideTransactions($unboundCalls)
            && $unboundState['attempt']['provider_reference'] === $unbound['session']['id']
            && $unboundState['order']['status'] === 'cancelled' && $unboundState['stock'] === 10,
            'unbound Stripe cancellation recovers the original idempotent session, binds it, then expires it before restoring stock');

        $zero = $newFixture('0.00');
        $zeroCalls = [];
        $zeroSession = array_replace($zero['session'], ['status' => 'complete', 'payment_status' => 'no_payment_required']);
        $zeroOrders = new App\Services\OrderService($transport($zeroCalls, static fn (): array => $zeroSession));
        check($conflict(fn () => $zeroOrders->cancelOrder($zero['id']))
            && $state($zero)['order']['payment_status'] === 'paid' && $state($zero)['stock'] === 9
            && $state($zero)['order']['inventory_released_at'] === null && $outsideTransactions($zeroCalls),
            'zero-total complete Stripe session requiring no payment is treated as paid before cancellation');
        $nonzero = $newFixture();
        $nonzeroBefore = $state($nonzero);
        $nonzeroCalls = [];
        $nonzeroOrders = new App\Services\OrderService($transport($nonzeroCalls, static fn (): array => array_replace($nonzero['session'], ['status' => 'complete', 'payment_status' => 'no_payment_required'])));
        check($conflict(fn () => $nonzeroOrders->cancelOrder($nonzero['id'])) && $state($nonzero) === $nonzeroBefore,
            'no-payment-required status cannot release a positive-total Stripe reservation');

        foreach (['id' => 'cs_test_changed_guard_binding', 'amount_total' => 2501] as $field => $value) {
            $mismatch = $newFixture();
            $mismatchBefore = $state($mismatch);
            $mismatchCalls = [];
            $mismatchOrders = new App\Services\OrderService($transport($mismatchCalls, static fn (): array => array_replace($mismatch['session'], [$field => $value])));
            check($conflict(fn () => $mismatchOrders->cancelOrder($mismatch['id']))
                && $state($mismatch) === $mismatchBefore && $outsideTransactions($mismatchCalls),
                'changed Stripe provider response ' . $field . ' prevents cancellation without changing inventory');
        }
        $changedExpiry = $newFixture();
        $changedBefore = $state($changedExpiry);
        $changedCalls = [];
        $changedOrders = new App\Services\OrderService($transport($changedCalls, static fn (string $method): array => $method === 'GET'
            ? $changedExpiry['session'] : array_replace($changedExpiry['session'], ['status' => 'expired', 'amount_total' => 2501])));
        check($conflict(fn () => $changedOrders->cancelOrder($changedExpiry['id']))
            && $state($changedExpiry) === $changedBefore && count($changedCalls) === 2 && $outsideTransactions($changedCalls),
            'Stripe expiry response is revalidated before local inventory can be released');

        $racedPaid = $newFixture();
        $racedCalls = [];
        $retrievals = 0;
        $racedOrders = new App\Services\OrderService($transport($racedCalls, static function (string $method) use ($racedPaid, &$retrievals): array {
            if ($method === 'POST') {
                throw new RuntimeException('Synthetic completion won expiration.');
            }
            $retrievals++;
            return $retrievals === 1 ? $racedPaid['session'] : array_replace($racedPaid['session'], [
                'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_guard_race_' . $racedPaid['id'],
            ]);
        }));
        check($conflict(fn () => $racedOrders->cancelOrder($racedPaid['id']))
            && $state($racedPaid)['order']['payment_status'] === 'paid' && $state($racedPaid)['stock'] === 9
            && $state($racedPaid)['order']['inventory_released_at'] === null
            && array_column($racedCalls, 'method') === ['GET', 'POST', 'GET'] && $outsideTransactions($racedCalls),
            'Stripe completion winning an expiration race is re-read and paid instead of releasing stock');

        $wrongProvider = $newFixture();
        $wrongProviderBefore = $state($wrongProvider);
        $legacyCallback = cmiCallback($wrongProvider['reference'], '25.00', '00', 'Approved', $testCmiStoreKey, $testCmiHashKey, $testCmiClientId);
        $legacyCallback['currency'] = '504';
        [$status] = httpRequest('POST', '/api/payments/callback', $legacyCallback);
        $GLOBALS['lastRaw'] = '[Stripe guard response omitted]';
        check($status === 400 && $state($wrongProvider) === $wrongProviderBefore,
            'a valid synthetic CMI signature cannot complete a persisted Stripe attempt');

        $reconciliation = $newFixture('25.00', true, true);
        $reconciliationBefore = $state($reconciliation);
        $reconciliationCalls = [];
        $reconciliationOrders = new App\Services\OrderService($transport($reconciliationCalls, static function (): array {
            throw new RuntimeException('Reconciliation should be checked before provider transport.');
        }));
        check($conflict(fn () => $reconciliationOrders->beginCardPaymentAttempt($reconciliation['id']))
            && $state($reconciliation) === $reconciliationBefore,
            'an older Stripe reconciliation flag prevents starting or reusing a newer payment attempt');
        check($conflict(fn () => $reconciliationOrders->cancelOrder($reconciliation['id']))
            && $conflict(fn () => $reconciliationOrders->adminUpdate($reconciliation['id'], ['status' => 'cancelled']))
            && $state($reconciliation) === $reconciliationBefore && $reconciliationCalls === [],
            'an older Stripe reconciliation flag prevents customer or admin inventory release before provider calls');
        check(!App\Core\Database::get()->inTransaction(), 'Stripe stock-release guards close transactions on all tested outcomes');
    } finally {
        foreach ($fixtures as $orderId) {
            $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$orderId]);
        }
        if ($productId > 0) {
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
        }
        $GLOBALS['lastRaw'] = '[Stripe guard response omitted]';
    }
})();
