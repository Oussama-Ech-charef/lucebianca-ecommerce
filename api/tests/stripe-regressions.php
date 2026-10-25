<?php

declare(strict_types=1);

/** Synthetic Stripe responses and signed webhooks; never calls an external provider. */
if (PHP_SAPI !== 'cli' || !defined('LB_API_TEST_RUNNER')) {
    http_response_code(404);
    exit;
}

(static function () use ($pdo, $dbName, $envFile, $repoRoot): void {
    $GLOBALS['lastRaw'] = '[Stripe response omitted]';
    if (preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', $dbName) !== 1
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
        throw new RuntimeException('Stripe regressions require the isolated test database.');
    }
    require_once $repoRoot . '/api/src/autoload.php';
    App\Core\Env::load((string) $envFile);
    if (App\Core\Env::get('APP_ENV') !== 'testing' || App\Core\Env::get('DB_NAME') !== $dbName
        || App\Core\Env::get('STRIPE_SECRET_KEY') !== 'sk_test_synthetic_not_a_real_key'
        || App\Core\Env::get('STRIPE_WEBHOOK_SECRET') !== 'whsec_synthetic_test_fixture_only') {
        throw new RuntimeException('Synthetic Stripe configuration is required.');
    }

    $fixtures = [];
    $productId = 0;
    $newFixture = static function (string $amount = '25.00', bool $bind = true) use ($pdo, &$fixtures, &$productId): array {
        if ($productId === 0) {
            $stmt = $pdo->prepare("INSERT INTO products (name, slug, base_price, is_active) VALUES ('Stripe fixture', ?, '25.00', 1)");
            $stmt->execute(['stripe-fixture-' . bin2hex(random_bytes(8))]);
            $productId = (int) $pdo->lastInsertId();
        }
        $marker = bin2hex(random_bytes(8));
        $stmt = $pdo->prepare("INSERT INTO product_variants (product_id, size, color, sku, stock_quantity) VALUES (?, 'M', ?, ?, 9)");
        $stmt->execute([$productId, 'Stripe-' . $marker, 'STRIPE-' . $marker]);
        $variantId = (int) $pdo->lastInsertId();
        $lookupToken = bin2hex(random_bytes(32));
        $stmt = $pdo->prepare("INSERT INTO orders
            (status, total_amount, subtotal_amount, shipping_cost, shipping_address, city, postal_code, customer_name, phone, email, lookup_token, payment_method, payment_status, payment_tracking_version)
            VALUES ('pending', ?, ?, '0.00', 'Synthetic address', 'Test city', '00000', 'Stripe fixture', '0600000000', NULL, ?, 'card', 'pending', 1)");
        $stmt->execute([$amount, $amount, $lookupToken]);
        $orderId = (int) $pdo->lastInsertId();
        $fixtures[] = $orderId;
        $stmt = $pdo->prepare('INSERT INTO order_items (order_id, product_variant_id, quantity, price_at_purchase) VALUES (?, ?, 1, ?)');
        $stmt->execute([$orderId, $variantId, $amount]);
        $reference = 'LB-' . $orderId . '-' . time() . random_int(100000000, 999999999);
        $sessionId = 'cs_test_synthetic_' . $marker;
        $stmt = $pdo->prepare("INSERT INTO payment_attempts (order_id, reference, amount, currency, provider, provider_reference, status)
            VALUES (?, ?, ?, 'mad', 'stripe', ?, 'pending')");
        $stmt->execute([$orderId, $reference, $amount, $bind ? $sessionId : null]);
        $session = [
            'id' => $sessionId, 'object' => 'checkout.session', 'mode' => 'payment', 'livemode' => false,
            'currency' => 'mad', 'amount_total' => App\Services\StripePaymentService::amountInCents($amount),
            'client_reference_id' => (string) $orderId,
            'metadata' => ['order_id' => (string) $orderId, 'attempt_reference' => $reference],
            'status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null,
            'expires_at' => time() + 3600, 'url' => 'https://checkout.stripe.com/c/pay/' . $sessionId,
        ];
        return ['id' => $orderId, 'variant' => $variantId, 'reference' => $reference, 'session' => $session, 'lookup' => $lookupToken];
    };
    $state = static function (array $fixture) use ($pdo): array {
        $stmt = $pdo->prepare('SELECT status, payment_status, inventory_released_at FROM orders WHERE id = ?');
        $stmt->execute([$fixture['id']]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = $pdo->prepare('SELECT * FROM payment_attempts WHERE reference = ?');
        $stmt->execute([$fixture['reference']]);
        $attempt = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = $pdo->prepare('SELECT stock_quantity FROM product_variants WHERE id = ?');
        $stmt->execute([$fixture['variant']]);
        return ['order' => $order, 'attempt' => $attempt, 'stock' => (int) $stmt->fetchColumn()];
    };
    $event = static function (array $session, string $type = 'checkout.session.completed'): array {
        return ['id' => 'evt_synthetic_' . bin2hex(random_bytes(8)), 'object' => 'event',
            'type' => $type, 'livemode' => false, 'data' => ['object' => $session]];
    };
    $signature = static function (string $raw, ?int $timestamp = null): string {
        $timestamp ??= time();
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $raw, 'whsec_synthetic_test_fixture_only');
    };
    $send = static function (array $payload, ?string $header = null) use ($signature): array {
        $raw = (string) json_encode($payload);
        $response = httpRequest('POST', '/api/payments/webhook', $payload, ['Stripe-Signature' => $header ?? $signature($raw)]);
        $GLOBALS['lastRaw'] = '[Stripe response omitted]';
        return $response;
    };
    $rejected = static function (callable $operation): bool {
        try {
            $operation();
            return false;
        } catch (InvalidArgumentException | App\Core\ConflictException) {
            return true;
        }
    };

    try {
        $fixture = $newFixture();
        $transportCalls = [];
        $stripe = new App\Services\StripePaymentService(static function (string $method, string $path, array $params, ?string $key) use (&$transportCalls, $fixture): array {
            $transportCalls[] = ['method' => $method, 'path' => $path, 'params' => $params, 'key' => $key];
            if (App\Core\Database::get()->inTransaction()) {
                throw new RuntimeException('Provider transport must run outside database transactions.');
            }
            return $fixture['session'];
        });
        $orders = new App\Services\OrderService($stripe);
        $attempts = new App\Repositories\PaymentAttemptRepository();
        $order = $orders->getOrder($fixture['id']);
        $attempt = $attempts->findByReference($fixture['reference'], false);
        $stripe->createCheckoutSession($order, $attempt);
        $stripe->createCheckoutSession($order, $attempt);
        check($transportCalls[0] === $transportCalls[1]
            && $transportCalls[0]['key'] === 'lb-checkout-' . $fixture['reference'],
            'Stripe creation retries reuse identical parameters and the persisted attempt idempotency key');
        $params = $transportCalls[0]['params'];
        check($params['mode'] === 'payment' && $params['allowed_payment_method_types'] === ['card']
            && $params['line_items'][0]['price_data']['currency'] === 'mad'
            && $params['line_items'][0]['price_data']['unit_amount'] === 2500
            && !isset($params['payment_intent_data']['capture_method']),
            'Stripe Checkout charges the server MAD cents with automatic capture');
        check(array_keys($params['metadata']) === ['order_id', 'attempt_reference']
            && $params['payment_intent_data']['metadata'] === $params['metadata']
            && !str_contains((string) json_encode($params['metadata']), $fixture['lookup']),
            'Stripe metadata contains reconciliation identifiers without guest credentials');
        $stripe->retrieveCheckoutSession($fixture['session']['id']);
        $stripe->expireCheckoutSession($fixture['session']['id']);
        check($transportCalls[2]['method'] === 'GET' && str_ends_with($transportCalls[2]['path'], $fixture['session']['id'])
            && $transportCalls[3]['method'] === 'POST' && str_ends_with($transportCalls[3]['path'], '/expire'),
            'Stripe session retrieval and expiry use the fixed provider resource path');
        check($rejected(static fn () => $stripe->retrieveCheckoutSession('../not-a-session')),
            'Stripe rejects malformed provider resource identifiers before transport');
        $badUrl = new App\Services\StripePaymentService(static fn (): array => array_replace($fixture['session'], ['url' => 'https://checkout.stripe.com.attacker.invalid/pay']));
        $unsafeUrlRejected = false;
        try {
            $badUrl->createCheckoutSession($order, $attempt);
        } catch (RuntimeException) {
            $unsafeUrlRejected = true;
        }
        check($unsafeUrlRejected, 'Stripe Checkout rejects an untrusted redirect hostname');

        $signedEvent = $event($fixture['session']);
        $raw = (string) json_encode($signedEvent);
        check($stripe->verifyWebhook($raw, $signature($raw))['id'] === $signedEvent['id'],
            'Stripe verifies the exact raw webhook body');
        check($rejected(static fn () => $stripe->verifyWebhook($raw . ' ', $signature($raw)))
            && $rejected(static fn () => $stripe->verifyWebhook($raw, $signature($raw, time() - 301)))
            && $rejected(static fn () => $stripe->verifyWebhook($raw, $signature($raw, time() + 301))),
            'Stripe rejects altered bytes and timestamps outside either side of tolerance');
        check($stripe->verifyWebhook($raw, 'v1=wrong,' . $signature($raw))['id'] === $signedEvent['id'],
            'Stripe accepts a valid rotated v1 signature alongside another signature');
        $wrongMode = array_replace($signedEvent, ['livemode' => true]);
        $wrongModeRaw = (string) json_encode($wrongMode);
        check($rejected(static fn () => $stripe->verifyWebhook($wrongModeRaw, $signature($wrongModeRaw))),
            'Stripe rejects a live webhook in the synthetic sandbox environment');

        [$status] = $send($signedEvent, 't=' . time() . ',v1=wrong');
        check($status === 400 && $state($fixture)['order']['payment_status'] === 'pending',
            'Stripe webhook rejects invalid signatures without changing an order');
        [$status] = $send($event([], 'unrelated.event'));
        check($status === 200, 'Stripe acknowledges irrelevant authenticated events without requiring a session');

        $completeUnpaid = array_replace($fixture['session'], ['status' => 'complete']);
        [$status] = $send($event($completeUnpaid));
        check($status === 200 && $state($fixture)['order']['payment_status'] === 'pending' && $state($fixture)['stock'] === 9,
            'A completed unpaid Stripe session remains pending with its reservation intact');
        [$status] = $send($event($fixture['session'], 'checkout.session.async_payment_failed'));
        check($status === 200 && $state($fixture)['attempt']['status'] === 'pending' && $state($fixture)['stock'] === 9,
            'An open Stripe session cannot release inventory even after a failure event');

        foreach (['amount_total' => 2501, 'currency' => 'usd', 'id' => 'cs_test_other_session', 'client_reference_id' => '0', 'livemode' => true] as $field => $value) {
            [$status] = $send($event(array_replace($completeUnpaid, [$field => $value])));
            check($status === 400 && $state($fixture)['attempt']['status'] === 'pending' && $state($fixture)['stock'] === 9,
                'Stripe webhook rejects a mismatched session ' . $field . ' before inventory changes');
        }

        $paid = array_replace($completeUnpaid, ['payment_status' => 'paid', 'payment_intent' => 'pi_synthetic_' . $fixture['id']]);
        $paidEvent = $event($paid);
        [$status] = $send($paidEvent);
        check($status === 200 && $state($fixture)['order']['payment_status'] === 'paid'
            && $state($fixture)['attempt']['status'] === 'paid' && $state($fixture)['stock'] === 9,
            'A matching paid Stripe session records payment without a second stock decrement');
        [$status] = $send($paidEvent);
        check($status === 200 && $state($fixture)['stock'] === 9, 'Duplicate Stripe webhook delivery is idempotent');
        [$status] = $send($event($completeUnpaid, 'checkout.session.async_payment_failed'));
        check($status === 200 && $state($fixture)['order']['payment_status'] === 'paid' && $state($fixture)['stock'] === 9,
            'A stale failed Stripe event cannot downgrade a paid attempt');

        $unbound = $newFixture('25.00', false);
        $unboundPaid = array_replace($unbound['session'], ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_synthetic_' . $unbound['id']]);
        [$status] = $send($event($unboundPaid, 'checkout.session.async_payment_succeeded'));
        check($status === 200 && $state($unbound)['attempt']['provider_reference'] === $unbound['session']['id']
            && $state($unbound)['order']['payment_status'] === 'paid',
            'A verified Stripe event recovers immutable session binding after an ambiguous creation response');

        $expired = $newFixture();
        $expiredSession = array_replace($expired['session'], ['status' => 'expired']);
        [$status] = $send($event($expiredSession, 'checkout.session.expired'));
        check($status === 200 && $state($expired)['order']['payment_status'] === 'failed'
            && $state($expired)['stock'] === 10 && $state($expired)['order']['inventory_released_at'] !== null,
            'A signed expired Stripe session releases inventory exactly once');
        [$status] = $send($event($expiredSession, 'checkout.session.expired'));
        check($status === 200 && $state($expired)['stock'] === 10, 'Repeated Stripe expiry does not restore stock twice');
        $lateExpiredPaid = array_replace($expired['session'], ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_synthetic_' . $expired['id']]);
        [$status] = $send($event($lateExpiredPaid));
        $lateExpiredState = $state($expired);
        check($status === 200 && $lateExpiredState['order']['payment_status'] === 'failed'
            && $lateExpiredState['stock'] === 10 && (int) $lateExpiredState['attempt']['reconciliation_required'] === 1
            && $lateExpiredState['attempt']['transaction_id'] === $lateExpiredPaid['payment_intent'],
            'Late Stripe payment after expiry preserves released stock and records its financial reference for reconciliation');

        $failed = $newFixture();
        $failedSession = array_replace($failed['session'], ['status' => 'complete', 'payment_intent' => 'pi_synthetic_' . $failed['id']]);
        [$status] = $send($event($failedSession, 'checkout.session.async_payment_failed'));
        check($status === 200 && $state($failed)['order']['payment_status'] === 'failed' && $state($failed)['stock'] === 10,
            'A signed terminal async failure releases the Stripe reservation');

        $late = $newFixture();
        $pdo->prepare("UPDATE orders SET status = 'cancelled', payment_status = 'failed', inventory_released_at = NOW() WHERE id = ?")->execute([$late['id']]);
        $pdo->prepare("UPDATE payment_attempts SET status = 'cancelled', completed_at = NOW() WHERE reference = ?")->execute([$late['reference']]);
        $pdo->prepare('UPDATE product_variants SET stock_quantity = 10 WHERE id = ?')->execute([$late['variant']]);
        $latePaid = array_replace($late['session'], ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_synthetic_' . $late['id']]);
        [$status] = $send($event($latePaid));
        $lateState = $state($late);
        check($status === 200 && $lateState['order']['status'] === 'cancelled' && $lateState['order']['payment_status'] === 'failed'
            && $lateState['stock'] === 10 && (int) $lateState['attempt']['reconciliation_required'] === 1,
            'Late Stripe money after cancellation records reconciliation without resurrecting stock or an order');

        $zero = $newFixture('0.00');
        $zeroSession = array_replace($zero['session'], ['status' => 'complete', 'payment_status' => 'no_payment_required']);
        [$status] = $send($event($zeroSession));
        check($status === 200 && $state($zero)['order']['payment_status'] === 'paid' && $state($zero)['stock'] === 9,
            'A complete zero-total Stripe session is fulfilled only when no payment is required');

        $reconciler = new App\Services\StripeSessionReconciler($stripe, $orders);
        check($reconciler->reconcileVerifiedSession([], 'unrelated.event') === null,
            'The shared Stripe reconciler ignores unsupported event types');
        check(!App\Core\Database::get()->inTransaction(), 'Stripe reconciliation leaves no database transaction open');
    } finally {
        foreach ($fixtures as $orderId) {
            $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$orderId]);
        }
        if ($productId > 0) {
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
        }
        $GLOBALS['lastRaw'] = '[Stripe response omitted]';
    }
})();
