<?php

declare(strict_types=1);

/** Exact checkout API contracts and durable retry/concurrency behavior. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    try {
        $input = json_decode((string) fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($input)
            || preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', (string) ($input['database'] ?? '')) !== 1
            || !is_file((string) ($input['environment'] ?? ''))
        ) {
            throw new RuntimeException('Isolated checkout configuration required.');
        }
        require __DIR__ . '/../src/autoload.php';
        App\Core\Env::load($input['environment']);
        if (App\Core\Env::get('APP_ENV') !== 'testing' || App\Core\Env::get('DB_NAME') !== $input['database']
            || App\Core\Env::get('RESEND_API_KEY', '') !== '') {
            throw new RuntimeException('Isolated checkout environment required.');
        }
        date_default_timezone_set((string) App\Core\Env::get('APP_TIMEZONE', 'Africa/Casablanca'));
        $connection = App\Core\Database::get();
        if ($connection->query('SELECT DATABASE()')->fetchColumn() !== $input['database']) {
            throw new RuntimeException('Unexpected checkout database.');
        }
        $connection->exec('SET SESSION innodb_lock_wait_timeout = 10');
        $orders = new App\Services\OrderService();
        echo json_encode(['ready' => true, 'connection' => (int) $connection->query('SELECT CONNECTION_ID()')->fetchColumn()]) . "\n";
        fflush(STDOUT);
        if (trim((string) fgets(STDIN)) !== 'go') {
            throw new RuntimeException('Checkout worker barrier missing.');
        }
        $result = [];
        try {
            $body = $input['body'];
            $order = $orders->placeOrder(
                $body['customer_name'], $body['phone'], $body['email'], $body['shipping_address'],
                $body['city'], $body['postal_code'], $body['payment_method'], $body['items'],
                null, $body['coupon_code'] ?? null, $input['key'], $body['expected_quote']
            );
            $result = ['outcome' => 'accepted', 'order' => $order->id, 'lookup_hash' => hash('sha256', (string) $order->lookupToken)];
        } catch (Throwable $error) {
            $result = ['outcome' => 'error', 'error_type' => $error::class];
            if ($error instanceof PDOException) {
                $code = (string) ($error->errorInfo[0] ?? $error->getCode());
                $result['sqlstate'] = preg_match('/^[A-Z0-9]{5}$/D', $code) === 1 ? $code : 'unknown';
                $result['driver_code'] = (int) ($error->errorInfo[1] ?? 0);
            }
        }
        echo json_encode($result + ['transaction_open' => $connection->inTransaction()]) . "\n";
        exit(0);
    } catch (Throwable) {
        fwrite(STDERR, "Checkout concurrency worker failed.\n");
        exit(1);
    }
}

(static function () use ($pdo, $dbName, $dbHost, $dbPort, $dbUser, $dbPass, $envFile, $repoRoot): void {
    $GLOBALS['lastRaw'] = '[checkout response omitted]';
    if (!defined('LB_API_TEST_RUNNER')
        || preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', $dbName) !== 1
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
        throw new RuntimeException('Checkout regressions require the isolated API runner.');
    }
    require_once $repoRoot . '/api/src/autoload.php';
    App\Core\Env::load((string) $envFile);
    if (App\Core\Env::get('APP_ENV') !== 'testing' || App\Core\Env::get('DB_NAME') !== $dbName) {
        throw new RuntimeException('Checkout regressions refuse a non-test service environment.');
    }
    $request = static function (string $method, string $path, ?array $body = null, array $headers = []): array {
        // The fifth argument skips only test-client enrichment; the server
        // has no special header, bypass, or alternative validation path.
        $response = httpRequest($method, $path, $body, $headers, true);
        $GLOBALS['lastRaw'] = '[checkout response omitted]';
        return $response;
    };
    [, , $csrf] = $request('GET', '/api/csrf-token');
    $csrfHeaders = ['X-CSRF-Token' => $csrf['csrf_token'] ?? ''];
    $keys = [];
    $newKey = static function () use (&$keys): string {
        $key = 'checkout-' . bin2hex(random_bytes(16));
        $keys[] = $key;
        return $key;
    };
    $setSetting = static function (string $key, string $value) use ($pdo): void {
        if ($key === 'shipping_cost') {
            $key = 'shipping_cities';
            $value = json_encode([['city' => 'Test city', 'cost' => $value]], JSON_THROW_ON_ERROR);
        }
        $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
    };
    $originalSettings = [];
    foreach (['shipping_cities', 'free_shipping_threshold', 'payment_cod_enabled', 'payment_whatsapp_enabled'] as $key) {
        $query = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $query->execute([$key]);
        $originalSettings[$key] = $query->fetch(PDO::FETCH_ASSOC);
    }
    $productId = 0;
    $couponIds = [];
    $userIds = [];
    $scratchCreated = false;
    $scratchName = $dbName . '_checkout024';
    $newFixture = static function () use ($pdo, &$productId): array {
        if ($productId === 0) {
            $query = $pdo->prepare("INSERT INTO products (name, slug, base_price, is_active) VALUES ('Checkout fixture', ?, '25.00', 1)");
            $query->execute(['checkout-fixture-' . bin2hex(random_bytes(8))]);
            $productId = (int) $pdo->lastInsertId();
        }
        $marker = bin2hex(random_bytes(8));
        $query = $pdo->prepare("INSERT INTO product_variants (product_id, size, color, sku, price, stock_quantity) VALUES (?, 'M', ?, ?, '25.00', 20)");
        $query->execute([$productId, 'Checkout-' . $marker, 'CHK-' . $marker]);
        $variantId = (int) $pdo->lastInsertId();
        $body = [
            'customer_name' => 'Checkout fixture', 'phone' => '06' . random_int(10000000, 99999999),
            'email' => 'checkout-' . $marker . '@example.test', 'shipping_address' => 'Synthetic checkout address',
            'city' => 'Test city', 'postal_code' => '00000', 'payment_method' => 'cod',
            'items' => [['variant_id' => $variantId, 'quantity' => 2]],
        ];
        return ['variant' => $variantId, 'body' => $body];
    };
    $quote = static function (array $body) use ($request, $csrfHeaders): array {
        [$status, , $response] = $request('POST', '/api/cart', ['items' => $body['items'], 'coupon_code' => $body['coupon_code'] ?? null, 'city' => $body['city']], $csrfHeaders);
        check($status === 200 && ($response['data']['valid'] ?? false) === true && is_array($response['data']['quote'] ?? null),
            'checkout fixture obtains an authoritative review quote');
        if ($status !== 200 || !is_array($response['data']['quote'] ?? null)) {
            throw new RuntimeException('Could not obtain synthetic checkout quote.');
        }
        return $response['data']['quote'];
    };
    $place = static function (array $body, ?string $key) use ($request, $csrfHeaders): array {
        return $request('POST', '/api/orders', $body, $csrfHeaders + ($key === null ? [] : ['Idempotency-Key' => $key]));
    };
    $state = static function (array $fixture, string $key) use ($pdo): array {
        $query = $pdo->prepare('SELECT stock_quantity FROM product_variants WHERE id = ?');
        $query->execute([$fixture['variant']]);
        $stock = (int) $query->fetchColumn();
        $query = $pdo->prepare('SELECT COUNT(DISTINCT order_id) FROM order_items WHERE product_variant_id = ?');
        $query->execute([$fixture['variant']]);
        $orders = (int) $query->fetchColumn();
        $query = $pdo->prepare('SELECT * FROM checkout_requests WHERE idempotency_key_hash = ?');
        $query->execute([hash('sha256', $key)]);
        return ['stock' => $stock, 'orders' => $orders, 'request' => $query->fetch(PDO::FETCH_ASSOC)];
    };
    $race = static function (array $fixture, array $body, string $key) use ($pdo, $dbName, $envFile): array {
        $workers = [];
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT id FROM product_variants WHERE id = ? FOR UPDATE');
            $lock->execute([$fixture['variant']]);
            $lock->fetchAll();
            for ($i = 0; $i < 2; $i++) {
                $process = proc_open([PHP_BINARY, __FILE__], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
                if (!is_resource($process)) {
                    throw new RuntimeException('Could not start checkout worker.');
                }
                $workers[] = ['process' => $process, 'pipes' => $pipes];
                fwrite($pipes[0], json_encode(['database' => $dbName, 'environment' => (string) $envFile, 'body' => $body, 'key' => $key], JSON_THROW_ON_ERROR) . "\n");
                fflush($pipes[0]);
                $ready = json_decode((string) fgets($pipes[1]), true);
                if (!is_array($ready) || ($ready['ready'] ?? false) !== true) {
                    throw new RuntimeException('Checkout worker did not reach its start barrier.');
                }
                $workers[array_key_last($workers)]['connection'] = (int) $ready['connection'];
            }
            foreach ($workers as $worker) {
                fwrite($worker['pipes'][0], "go\n");
                fflush($worker['pipes'][0]);
            }
            $blocked = [];
            $deadline = microtime(true) + 5;
            do {
                foreach ($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $thread) {
                    $sql = (string) ($thread['Info'] ?? '');
                    if (in_array((int) $thread['Id'], array_column($workers, 'connection'), true)
                        && (preg_match('/\bFOR\s+UPDATE\b/i', $sql) === 1
                            || preg_match('/^\s*(?:INSERT|UPDATE)\b[\s\S]*\bcheckout_requests\b/i', $sql) === 1)) {
                        $blocked[(int) $thread['Id']] = true;
                    }
                }
                if (count($blocked) === 2) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            check(count($blocked) === 2, 'concurrent duplicate checkout requests reach their transaction barriers');
            $pdo->commit();
            $results = [];
            foreach ($workers as $worker) {
                fclose($worker['pipes'][0]);
                $output = trim((string) stream_get_contents($worker['pipes'][1]));
                $error = trim((string) stream_get_contents($worker['pipes'][2]));
                fclose($worker['pipes'][1]);
                fclose($worker['pipes'][2]);
                $code = proc_close($worker['process']);
                $result = json_decode($output, true);
                $diagnostic = is_array($result) && ($result['outcome'] ?? '') === 'error'
                    ? ' (' . ($result['error_type'] ?? 'unknown') . '; SQLSTATE ' . ($result['sqlstate'] ?? 'n/a') . '; driver ' . (int) ($result['driver_code'] ?? 0) . ')' : '';
                check($code === 0 && $error === '' && is_array($result) && ($result['outcome'] ?? '') === 'accepted',
                    'concurrent checkout worker succeeds without infrastructure errors' . $diagnostic);
                $results[] = is_array($result) ? $result : ['outcome' => 'error', 'transaction_open' => true];
            }
            $workers = [];
            return $results;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($workers as $worker) {
                if (is_resource($worker['process'])) {
                    proc_terminate($worker['process']);
                }
                foreach ($worker['pipes'] as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                if (is_resource($worker['process'])) {
                    proc_close($worker['process']);
                }
            }
        }
    };
    $seedReservedOrder = static function (array $fixture, string $method = 'cod', string $status = 'pending',
        string $payment = 'pending', int $ageHours = 0, ?int $userId = null, bool $released = false) use ($pdo): int {
        $body = $fixture['body'];
        $query = $pdo->prepare("INSERT INTO orders
            (user_id, status, total_amount, subtotal_amount, shipping_cost, shipping_address, city, postal_code,
             customer_name, phone, email, lookup_token, payment_method, payment_status, payment_tracking_version, created_at)
            VALUES (?, ?, '25.00', '25.00', '0.00', ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, DATE_SUB(NOW(), INTERVAL ? HOUR))");
        $query->execute([$userId, $status, $body['shipping_address'], $body['city'], $body['postal_code'],
            $body['customer_name'], $body['phone'], $body['email'], bin2hex(random_bytes(32)), $method, $payment, $ageHours]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO order_items (order_id, product_variant_id, quantity, price_at_purchase) VALUES (?, ?, 1, '25.00')")->execute([$id, $fixture['variant']]);
        if ($released) {
            $pdo->prepare('UPDATE orders SET inventory_released_at = NOW() WHERE id = ?')->execute([$id]);
        } else {
            $pdo->prepare('UPDATE product_variants SET stock_quantity = stock_quantity - 1 WHERE id = ?')->execute([$fixture['variant']]);
        }
        return $id;
    };
    $runGuard = static function (int $maximum, int $attempts, string $client, ?int $userId, string $email, string $phone): array {
        $connection = App\Core\Database::get();
        $guard = new App\Services\CheckoutAbuseGuard($maximum, $attempts, 900, $client);
        $connection->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $connection->beginTransaction();
        try {
            $guard->assertAllowed($userId, $email, $phone);
            return ['allowed' => true, 'retry_after' => null];
        } catch (App\Core\RateLimitException $error) {
            return ['allowed' => false, 'retry_after' => $error->retryAfter];
        } finally {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            $guard->release();
            $guard->release();
        }
    };

    try {
        $setSetting('shipping_cost', '5.00');
        $setSetting('free_shipping_threshold', '0');
        $setSetting('payment_cod_enabled', '1');
        $setSetting('payment_whatsapp_enabled', '1');
        $required = $newFixture();
        $review = $quote($required['body']);
        $quoteTypes = is_int($review['items'][0]['variant_id'] ?? null)
            && is_int($review['items'][0]['quantity'] ?? null) && is_string($review['items'][0]['unit_price'] ?? null);
        foreach (['subtotal_amount', 'discount_amount', 'shipping_cost', 'total_amount'] as $moneyKey) {
            $quoteTypes = $quoteTypes && is_string($review[$moneyKey] ?? null);
        }
        check($quoteTypes && $review == ['items' => [['variant_id' => $required['variant'], 'quantity' => 2, 'unit_price' => '25.00']],
            'subtotal_amount' => '50.00', 'discount_amount' => '0.00', 'shipping_cost' => '5.00', 'total_amount' => '55.00', 'coupon_code' => null],
            'cart review quote exposes normalized items and exact authoritative money strings');
        $key = $newKey();
        [$status] = $place($required['body'] + ['expected_quote' => $review], null);
        check($status === 422 && $state($required, $key)['orders'] === 0, 'exact checkout API rejects a missing idempotency key');
        [$status] = $place($required['body'], $key);
        check($status === 422 && $state($required, $key)['request'] === false, 'exact checkout API rejects a missing review quote without claiming its key');
        foreach (['short', str_repeat('x', 129), 'invalid checkout key with spaces'] as $invalidKey) {
            [$status] = $place($required['body'] + ['expected_quote' => $review], $invalidKey);
            check($status === 422 && $state($required, $key)['stock'] === 20, 'exact checkout API rejects malformed idempotency keys before reserving stock');
        }
        foreach ([[], ['items' => []], 'not-a-quote'] as $invalidQuote) {
            [$status] = $place($required['body'] + ['expected_quote' => $invalidQuote], $key);
            check($status === 422 && $state($required, $key)['request'] === false, 'exact checkout API rejects malformed review quotes without persisting a claim');
        }

        $body = $required['body'] + ['expected_quote' => $review];
        [$status, , $created] = $place($body, $key);
        $createdOrder = $created['data'] ?? [];
        $createdState = $state($required, $key);
        check($status === 201 && (int) ($createdOrder['id'] ?? 0) > 0 && is_string($createdOrder['lookup_token'] ?? null)
            && $createdState['stock'] === 18 && $createdState['orders'] === 1
            && (int) ($createdState['request']['order_id'] ?? 0) === (int) $createdOrder['id'],
            'reviewed checkout commits its key, one order and one inventory reservation together');
        [$status, , $replayed] = $place($body, $key);
        check(in_array($status, [200, 201], true) && ($replayed['data']['id'] ?? null) === ($createdOrder['id'] ?? null)
            && ($replayed['data']['lookup_token'] ?? null) === ($createdOrder['lookup_token'] ?? null) && $state($required, $key) === $createdState,
            'identical checkout replay returns the original order and lookup token without another reservation');
        $pdo->prepare("UPDATE product_variants SET stock_quantity = 0, price = '99.00' WHERE id = ?")->execute([$required['variant']]);
        $pdo->prepare('UPDATE products SET is_active = 0 WHERE id = ?')->execute([$productId]);
        $setSetting('payment_cod_enabled', '0');
        $setSetting('shipping_cost', '99.00');
        $changedEnvironment = $state($required, $key);
        [$status, , $replayed] = $place($body, $key);
        check(in_array($status, [200, 201], true) && ($replayed['data']['id'] ?? null) === ($createdOrder['id'] ?? null)
            && ($replayed['data']['lookup_token'] ?? null) === ($createdOrder['lookup_token'] ?? null) && $state($required, $key) === $changedEnvironment,
            'completed checkout replay precedes stock, active-product, price and payment-configuration validation');
        [$status] = $place(array_replace($body, ['customer_name' => 'Different checkout intent']), $key);
        check($status === 409 && $state($required, $key) === $changedEnvironment, 'a used checkout key rejects changed intent even after stock or payment configuration changes');
        $pdo->prepare('UPDATE products SET is_active = 1 WHERE id = ?')->execute([$productId]);
        $setSetting('payment_cod_enabled', '1');
        $setSetting('shipping_cost', '5.00');

        $priceDrift = $newFixture();
        $oldQuote = $quote($priceDrift['body']);
        $driftKey = $newKey();
        $pdo->prepare("UPDATE product_variants SET price = '26.00' WHERE id = ?")->execute([$priceDrift['variant']]);
        [$status, , $changed] = $place($priceDrift['body'] + ['expected_quote' => $oldQuote], $driftKey);
        $driftState = $state($priceDrift, $driftKey);
        check($status === 409 && ($changed['code'] ?? null) === 'quote_changed'
            && ($changed['quote']['items'][0]['unit_price'] ?? null) === '26.00'
            && ($changed['quote']['total_amount'] ?? null) === '57.00'
            && $driftState === ['stock' => 20, 'orders' => 0, 'request' => false],
            'price drift returns a fresh review quote and rolls back order, stock and idempotency claim');
        [$status, , $reconfirmed] = $place($priceDrift['body'] + ['expected_quote' => $changed['quote'] ?? []], $driftKey);
        check($status === 201 && ($reconfirmed['data']['total_amount'] ?? null) === '57.00' && $state($priceDrift, $driftKey)['stock'] === 18,
            'explicitly reconfirming the replacement quote can reuse the uncommitted checkout key');

        $shippingDrift = $newFixture();
        $shippingQuote = $quote($shippingDrift['body']);
        $shippingKey = $newKey();
        $setSetting('shipping_cost', '8.00');
        [$status, , $changed] = $place($shippingDrift['body'] + ['expected_quote' => $shippingQuote], $shippingKey);
        check($status === 409 && ($changed['code'] ?? null) === 'quote_changed'
            && ($changed['quote']['shipping_cost'] ?? null) === '8.00'
            && $state($shippingDrift, $shippingKey) === ['stock' => 20, 'orders' => 0, 'request' => false],
            'shipping configuration drift requires review and creates no order or stock hold');
        $setSetting('shipping_cost', '5.00');

        $couponDrift = $newFixture();
        $couponCode = 'CHK' . strtoupper(bin2hex(random_bytes(8)));
        $insertCoupon = $pdo->prepare("INSERT INTO coupons (code, discount_type, discount_value, is_active) VALUES (?, 'fixed', '5.00', 1)");
        $insertCoupon->execute([$couponCode]);
        $couponId = (int) $pdo->lastInsertId();
        $couponIds[] = $couponId;
        $couponDrift['body']['coupon_code'] = $couponCode;
        $couponQuote = $quote($couponDrift['body']);
        $couponKey = $newKey();
        $pdo->prepare("UPDATE coupons SET discount_value = '7.00' WHERE id = ?")->execute([$couponId]);
        [$status, , $changed] = $place($couponDrift['body'] + ['expected_quote' => $couponQuote], $couponKey);
        check($status === 409 && ($changed['code'] ?? null) === 'quote_changed'
            && ($changed['quote']['discount_amount'] ?? null) === '7.00' && ($changed['quote']['coupon_code'] ?? null) === $couponCode
            && $state($couponDrift, $couponKey) === ['stock' => 20, 'orders' => 0, 'request' => false],
            'coupon value drift returns its authoritative discount for review without reserving stock');

        $stockDrift = $newFixture();
        $stockQuote = $quote($stockDrift['body']);
        $stockKey = $newKey();
        $pdo->prepare('UPDATE product_variants SET stock_quantity = 1 WHERE id = ?')->execute([$stockDrift['variant']]);
        [$status] = $place($stockDrift['body'] + ['expected_quote' => $stockQuote], $stockKey);
        check($status === 409 && $state($stockDrift, $stockKey) === ['stock' => 1, 'orders' => 0, 'request' => false],
            'stock becoming insufficient aborts checkout without persisting an order or key');

        $concurrent = $newFixture();
        $concurrentBody = $concurrent['body'] + ['expected_quote' => $quote($concurrent['body'])];
        $concurrentKey = $newKey();
        $results = $race($concurrent, $concurrentBody, $concurrentKey);
        $concurrentState = $state($concurrent, $concurrentKey);
        check(count($results) === 2 && ($results[0]['outcome'] ?? null) === 'accepted' && ($results[1]['outcome'] ?? null) === 'accepted'
            && ($results[0]['order'] ?? null) === ($results[1]['order'] ?? null)
            && ($results[0]['lookup_hash'] ?? null) === ($results[1]['lookup_hash'] ?? null)
            && !in_array(true, array_column($results, 'transaction_open'), true)
            && $concurrentState['stock'] === 18 && $concurrentState['orders'] === 1
            && (int) ($concurrentState['request']['order_id'] ?? 0) === (int) ($results[0]['order'] ?? 0),
            'concurrent identical checkout requests return one order and lookup token with one inventory reservation');

        $capFixture = $newFixture();
        $query = $pdo->prepare("INSERT INTO users (name, email, password_hash, email_verified) VALUES ('Checkout guard fixture', ?, ?, 1)");
        $query->execute(['checkout-user-' . bin2hex(random_bytes(8)) . '@example.test', password_hash('SyntheticCheckoutGuard123!', PASSWORD_DEFAULT)]);
        $guardUser = (int) $pdo->lastInsertId();
        $userIds[] = $guardUser;
        $firstPending = $seedReservedOrder($capFixture, 'cod', 'pending', 'pending', 0, $guardUser);
        $seedReservedOrder($capFixture, 'whatsapp', 'pending', 'pending', 0, $guardUser);
        $guardClient = 'synthetic-guard-cap-' . bin2hex(random_bytes(8));
        $emailLimit = $runGuard(2, 1000, $guardClient, null, strtoupper($capFixture['body']['email']), '0799999991');
        check(!$emailLimit['allowed'] && $emailLimit['retry_after'] > 0, 'unconfirmed checkout cap matches normalized email even when the supplied phone differs');
        $phone = $capFixture['body']['phone'];
        $formattedPhone = substr($phone, 0, 2) . ' ' . substr($phone, 2, 4) . ' ' . substr($phone, 6);
        $phoneLimit = $runGuard(2, 1000, $guardClient, null, 'unmatched-checkout-' . bin2hex(random_bytes(6)) . '@example.test', $formattedPhone);
        check(!$phoneLimit['allowed'], 'unconfirmed checkout cap matches normalized phone independently of email');
        $userLimit = $runGuard(2, 1000, $guardClient, $guardUser, 'unmatched-user-' . bin2hex(random_bytes(6)) . '@example.test', '0799999992');
        check(!$userLimit['allowed'], 'unconfirmed checkout cap matches the authenticated user independently of contact details');
        $pdo->prepare("UPDATE orders SET status = 'processing' WHERE id = ?")->execute([$firstPending]);
        $seedReservedOrder($capFixture, 'cod', 'processing');
        $seedReservedOrder($capFixture, 'cod', 'pending', 'paid');
        $seedReservedOrder($capFixture, 'cod', 'pending', 'failed');
        $seedReservedOrder($capFixture, 'cod', 'pending', 'pending', 0, null, true);
        $notLimited = $runGuard(2, 1000, $guardClient, $guardUser, $capFixture['body']['email'], $phone);
        check($notLimited['allowed'], 'processing, paid, failed and released orders do not consume the unconfirmed pending-order cap');

        $rateFixture = $newFixture();
        $rateClient = 'synthetic-checkout-rate-' . bin2hex(random_bytes(8));
        $rateFirst = $runGuard(1000, 2, $rateClient, null, $rateFixture['body']['email'], $rateFixture['body']['phone']);
        $rateSecond = $runGuard(1000, 2, $rateClient, null, $rateFixture['body']['email'], $rateFixture['body']['phone']);
        $rateThird = $runGuard(1000, 2, $rateClient, null, $rateFixture['body']['email'], $rateFixture['body']['phone']);
        check($rateFirst['allowed'] && $rateSecond['allowed'] && !$rateThird['allowed']
            && $rateThird['retry_after'] > 0 && $rateThird['retry_after'] <= 900,
            'new logical checkout attempts enforce the configured client budget and expose a positive retry delay');
        check(!App\Core\Database::get()->inTransaction(), 'checkout guard rejection and repeated release close the owning test transaction');

        $offlineOrders = new App\Services\OrderService();
        foreach (['cod', 'whatsapp'] as $method) {
            $expiredFixture = $newFixture();
            $expiredId = $seedReservedOrder($expiredFixture, $method, 'pending', 'pending', 49);
            $expired = $offlineOrders->expireUnconfirmedOfflineOrder($expiredId, 48);
            $expiredOrder = $offlineOrders->getOrder($expiredId);
            $expiryKey = $newKey();
            check($expired && $expiredOrder->status === 'cancelled' && $expiredOrder->paymentStatus === 'pending'
                && $expiredOrder->inventoryReleasedAt !== null && $state($expiredFixture, $expiryKey)['stock'] === 20,
                'unconfirmed ' . $method . ' orders older than 48 hours cancel and restore inventory without inventing a payment result');
            check(!$offlineOrders->expireUnconfirmedOfflineOrder($expiredId, 48)
                && $state($expiredFixture, $expiryKey)['stock'] === 20,
                'repeated offline ' . $method . ' expiry does not restore inventory twice');
        }
        foreach ([['cod', 'pending', 'pending', 47], ['cod', 'processing', 'pending', 49],
            ['whatsapp', 'pending', 'paid', 49], ['card', 'pending', 'pending', 49]] as [$method, $status, $payment, $hours]) {
            $retainedFixture = $newFixture();
            $retainedId = $seedReservedOrder($retainedFixture, $method, $status, $payment, $hours);
            $retained = $offlineOrders->getOrder($retainedId)->toArray();
            check(!$offlineOrders->expireUnconfirmedOfflineOrder($retainedId, 48)
                && $offlineOrders->getOrder($retainedId)->toArray() === $retained
                && $state($retainedFixture, $newKey())['stock'] === 19,
                'offline expiry preserves ' . $method . '/' . $status . '/' . $payment . ' orders at age ' . $hours . ' hours');
        }

        if (strlen($scratchName) > 64) {
            throw new RuntimeException('Checkout migration scratch name exceeds the engine limit.');
        }
        $pdo->exec("CREATE DATABASE `{$scratchName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $scratchCreated = true;
        $scratch = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$scratchName};charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $scratch->exec("CREATE TABLE orders LIKE `{$dbName}`.orders");
        $existingOrder = $scratch->prepare("INSERT INTO orders (total_amount, shipping_address, customer_name, phone, lookup_token, payment_method) VALUES ('25.00', 'Existing address', 'Existing order', '0600000000', ?, 'cod')");
        $existingOrder->execute([bin2hex(random_bytes(32))]);
        $migration = (string) file_get_contents($repoRoot . '/database/migrations/024_create_checkout_requests.sql');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            foreach (App\Core\MigrationRunner::executableStatements($migration) as $sql) {
                $result = $scratch->query($sql);
                if ($result instanceof PDOStatement) {
                    $result->closeCursor();
                }
            }
        }
        check((int) $scratch->query('SELECT COUNT(*) FROM orders')->fetchColumn() === 1
            && (int) $scratch->query('SELECT COUNT(*) FROM checkout_requests')->fetchColumn() === 0,
            'migration 024 runs twice without altering existing orders or inventing completed checkout requests');
        $scratchKey = hash('sha256', 'synthetic-checkout-migration-key');
        $scratch->prepare('INSERT INTO checkout_requests (idempotency_key_hash, request_hash, order_id) VALUES (?, ?, 1)')->execute([$scratchKey, hash('sha256', 'synthetic-checkout-intent')]);
        $restricted = false;
        try {
            $scratch->exec('DELETE FROM orders WHERE id = 1');
        } catch (PDOException $error) {
            $restricted = (string) $error->getCode() === '23000';
        }
        check($restricted && (int) $scratch->query('SELECT COUNT(*) FROM checkout_requests')->fetchColumn() === 1,
            'checkout idempotency history prevents deletion of its referenced order');
        $scratch = null;
        check(!App\Core\Database::get()->inTransaction(), 'checkout successes, quote conflicts and duplicate requests close their transactions');
    } finally {
        if ($scratchCreated) {
            $pdo->exec("DROP DATABASE IF EXISTS `{$scratchName}`");
        }
        if ($productId > 0) {
            $query = $pdo->prepare('SELECT DISTINCT oi.order_id FROM order_items oi JOIN product_variants v ON v.id = oi.product_variant_id WHERE v.product_id = ?');
            $query->execute([$productId]);
            foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $orderId) {
                $pdo->prepare('DELETE FROM checkout_requests WHERE order_id = ?')->execute([$orderId]);
                $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$orderId]);
            }
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
        }
        foreach ($keys as $key) {
            $pdo->prepare('DELETE FROM checkout_requests WHERE idempotency_key_hash = ?')->execute([hash('sha256', $key)]);
        }
        foreach ($couponIds as $couponId) {
            $pdo->prepare('DELETE FROM coupons WHERE id = ?')->execute([$couponId]);
        }
        foreach ($userIds as $userId) {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        }
        foreach ($originalSettings as $key => $original) {
            if ($original === false) {
                $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$key]);
            } else {
                $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $original['setting_value']]);
            }
        }
        $GLOBALS['lastRaw'] = '[checkout response omitted]';
    }
})();
