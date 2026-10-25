<?php

declare(strict_types=1);

/** Payment state/inventory regressions. Included only by the isolated API runner. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// The same file serves as a CLI race worker. No credentials appear on argv.
if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    try {
        $input = json_decode((string) fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($input)
            || preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', (string) ($input['database'] ?? '')) !== 1
            || !is_file((string) ($input['environment'] ?? ''))
        ) {
            throw new RuntimeException('Isolated payment test configuration required.');
        }
        require __DIR__ . '/../src/autoload.php';
        App\Core\Env::load($input['environment']);
        if (App\Core\Env::get('APP_ENV') !== 'testing' || App\Core\Env::get('DB_NAME') !== $input['database']) {
            throw new RuntimeException('Isolated payment test environment required.');
        }
        date_default_timezone_set((string) App\Core\Env::get('APP_TIMEZONE', 'Africa/Casablanca'));
        $connection = App\Core\Database::get();
        if ($connection->query('SELECT DATABASE()')->fetchColumn() !== $input['database']) {
            throw new RuntimeException('Unexpected payment test database.');
        }
        $connection->exec('SET SESSION innodb_lock_wait_timeout = 10');
        $orders = new App\Services\OrderService();
        echo json_encode(['ready' => true, 'connection' => (int) $connection->query('SELECT CONNECTION_ID()')->fetchColumn()]) . "\n";
        fflush(STDOUT);
        if (trim((string) fgets(STDIN)) !== 'go') {
            throw new RuntimeException('Payment test barrier missing.');
        }
        try {
            $id = (int) $input['order'];
            switch ($input['operation'] ?? '') {
                case 'retry':
                    $orders->beginCardPaymentAttempt($id);
                    break;
                case 'paid':
                    $orders->applyCardPaymentResult($id, (string) $input['reference'], 'paid', 'synthetic-race-transaction');
                    break;
                case 'cancel':
                    $orders->cancelOrder($id);
                    break;
                default:
                    throw new RuntimeException('Unsupported payment test operation.');
            }
            $outcome = 'accepted';
        } catch (App\Core\ConflictException) {
            $outcome = 'conflict';
        } catch (Throwable) {
            $outcome = 'error';
        }
        echo json_encode(['outcome' => $outcome, 'transaction_open' => $connection->inTransaction()]) . "\n";
        exit(0);
    } catch (Throwable) {
        fwrite(STDERR, "Payment regression worker failed.\n");
        exit(1);
    }
}

(static function () use ($pdo, $dbName, $dbHost, $dbPort, $dbUser, $dbPass, $envFile, $repoRoot, $testCmiClientId, $testCmiStoreKey, $testCmiHashKey): void {
    $GLOBALS['lastRaw'] = '[payment response omitted]';
    if (!defined('LB_API_TEST_RUNNER')
        || preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', $dbName) !== 1
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName
    ) {
        throw new RuntimeException('Payment regressions require the isolated API runner.');
    }
    require_once $repoRoot . '/api/src/autoload.php';
    App\Core\Env::load((string) $envFile);
    if (App\Core\Env::get('APP_ENV') !== 'testing' || App\Core\Env::get('DB_NAME') !== $dbName) {
        throw new RuntimeException('Payment regressions refuse a non-test service environment.');
    }
    $request = static function (string $method, string $path, ?array $body = null, array $headers = []): array {
        $result = httpRequest($method, $path, $body, $headers);
        $GLOBALS['lastRaw'] = '[payment response omitted]';
        return $result;
    };
    [, , $csrf] = $request('GET', '/api/csrf-token');
    $csrfHeaders = ['X-CSRF-Token' => $csrf['csrf_token'] ?? ''];
    $service = new App\Services\OrderService();
    $fixtureOrders = [];
    $productId = 0;
    $scratchName = $dbName . '_payment023';
    $scratchCreated = false;

    $newOrder = static function (int $trackingVersion = 1, string $method = 'card') use ($pdo, &$productId, &$fixtureOrders): array {
        if ($productId === 0) {
            $insert = $pdo->prepare("INSERT INTO products (name, slug, base_price, is_active) VALUES ('Payment regression fixture', ?, '25.00', 1)");
            $insert->execute(['payment-regression-' . bin2hex(random_bytes(8))]);
            $productId = (int) $pdo->lastInsertId();
        }
        $marker = bin2hex(random_bytes(6));
        // Ten physical units; this fixture has already reserved one.
        $insert = $pdo->prepare("INSERT INTO product_variants (product_id, size, color, sku, stock_quantity) VALUES (?, 'M', ?, ?, 9)");
        $insert->execute([$productId, 'Color-' . $marker, 'PAY-' . $marker]);
        $variantId = (int) $pdo->lastInsertId();
        $lookup = bin2hex(random_bytes(32));
        $insert = $pdo->prepare("INSERT INTO orders
            (status, total_amount, subtotal_amount, shipping_cost, shipping_address, city, postal_code, customer_name, phone, email, lookup_token, payment_method, payment_status, payment_tracking_version)
            VALUES ('pending', '25.00', '25.00', '0.00', 'Synthetic test address', 'Test city', '00000', 'Payment fixture', '0600000000', NULL, ?, ?, 'pending', ?)");
        $insert->execute([$lookup, $method, $trackingVersion]);
        $id = (int) $pdo->lastInsertId();
        $fixtureOrders[] = $id;
        $insert = $pdo->prepare("INSERT INTO order_items (order_id, product_variant_id, quantity, price_at_purchase) VALUES (?, ?, 1, '25.00')");
        $insert->execute([$id, $variantId]);
        return ['id' => $id, 'token' => $lookup, 'variant' => $variantId];
    };
    $stock = static function (array $fixture) use ($pdo): int {
        $query = $pdo->prepare('SELECT stock_quantity FROM product_variants WHERE id = ?');
        $query->execute([$fixture['variant']]);
        return (int) $query->fetchColumn();
    };
    $state = static function (array $fixture) use ($pdo, $stock): array {
        $query = $pdo->prepare('SELECT status, payment_status, inventory_released_at, total_amount FROM orders WHERE id = ?');
        $query->execute([$fixture['id']]);
        $order = $query->fetch(PDO::FETCH_ASSOC);
        $query = $pdo->prepare('SELECT reference, amount, currency, status, transaction_id, completed_at FROM payment_attempts WHERE order_id = ? ORDER BY id');
        $query->execute([$fixture['id']]);
        return ['order' => $order, 'stock' => $stock($fixture), 'attempts' => $query->fetchAll(PDO::FETCH_ASSOC)];
    };
    $initiate = static function (array $fixture) use ($request, $csrfHeaders): array {
        [$status, , $body] = $request('POST', '/api/payments/initiate', ['order_id' => $fixture['id'], 'lookup_token' => $fixture['token']], $csrfHeaders);
        check($status === 200 && is_string($body['data']['form_fields']['oid'] ?? null), 'payment fixture receives an issued gateway reference');
        if ($status !== 200 || !is_string($body['data']['form_fields']['oid'] ?? null)) {
            throw new RuntimeException('Could not initialize isolated payment fixture.');
        }
        return $body['data']['form_fields'];
    };
    $callback = static function (string $reference, string $target = 'paid', string $amount = '25.00', string $currency = '504', ?string $client = null) use ($testCmiClientId, $testCmiStoreKey, $testCmiHashKey): array {
        $data = cmiCallback($reference, $amount, $target === 'paid' ? '00' : '05', $target === 'paid' ? 'Approved' : 'Declined', $testCmiStoreKey, $testCmiHashKey, $client ?? $testCmiClientId);
        $data['currency'] = $currency;
        return $data;
    };
    $send = static function (array $data) use ($request): array {
        return $request('POST', '/api/payments/callback', $data);
    };
    $conflicts = static function (callable $operation): bool {
        try {
            $operation();
            return false;
        } catch (App\Core\ConflictException) {
            return true;
        }
    };

    $race = static function (array $fixture, array $operations, string $label) use ($pdo, $dbName, $envFile): array {
        $workers = [];
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT id FROM orders WHERE id = ? FOR UPDATE');
            $lock->execute([$fixture['id']]);
            $lock->fetchAll();
            foreach ($operations as $operation) {
                $process = proc_open([PHP_BINARY, __FILE__], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
                if (!is_resource($process)) {
                    throw new RuntimeException('Could not start payment race worker.');
                }
                $worker = ['process' => $process, 'pipes' => $pipes];
                $workers[] = $worker;
                fwrite($pipes[0], json_encode($operation + ['order' => $fixture['id'], 'database' => $dbName, 'environment' => (string) $envFile], JSON_THROW_ON_ERROR) . "\n");
                fflush($pipes[0]);
                $ready = json_decode((string) fgets($pipes[1]), true);
                if (!is_array($ready) || ($ready['ready'] ?? false) !== true) {
                    throw new RuntimeException('Payment worker did not reach the barrier.');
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
                    if (in_array((int) $thread['Id'], array_column($workers, 'connection'), true)
                        && preg_match('/\bFOR\s+UPDATE\b/i', (string) ($thread['Info'] ?? '')) === 1
                    ) {
                        $blocked[(int) $thread['Id']] = true;
                    }
                }
                if (count($blocked) === 2) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            check(count($blocked) === 2, $label . ': both operations reach the order lock concurrently');
            $pdo->commit();
            $results = [];
            foreach ($workers as $worker) {
                fclose($worker['pipes'][0]);
                $output = (string) stream_get_contents($worker['pipes'][1]);
                $errors = (string) stream_get_contents($worker['pipes'][2]);
                fclose($worker['pipes'][1]);
                fclose($worker['pipes'][2]);
                $code = proc_close($worker['process']);
                $result = json_decode(trim($output), true);
                check($code === 0 && trim($errors) === '' && is_array($result) && ($result['outcome'] ?? 'error') !== 'error', $label . ': worker completes without infrastructure errors');
                $results[] = is_array($result) ? $result : ['outcome' => 'error', 'transaction_open' => true];
            }
            $workers = [];
            check(!in_array(true, array_column($results, 'transaction_open'), true), $label . ': both transactions are closed');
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

    try {
        $fixture = $newOrder();
        $issued = $initiate($fixture);
        $before = $state($fixture);
        check(count($before['attempts']) === 1 && $before['attempts'][0]['reference'] === $issued['oid']
            && $before['attempts'][0]['amount'] === '25.00' && $before['attempts'][0]['currency'] === '504',
            'payment initiation persists the exact reference, amount and currency sent to the gateway');
        $repeat = $initiate($fixture);
        check($repeat['oid'] === $issued['oid'] && $state($fixture) === $before, 'repeated pending initiation reuses its attempt without reserving stock twice');
        foreach ([
            [$callback($issued['oid'], 'paid', '0.01'), 400, 'amount mismatch'],
            [$callback($issued['oid'], 'paid', '25.00junk'), 400, 'malformed amount'],
            [$callback($issued['oid'], 'paid', '25.00', '840'), 400, 'currency mismatch'],
            [$callback($issued['oid'], 'paid', '25.00', '504', 'different-synthetic-merchant'), 400, 'merchant mismatch'],
            [$callback('LB-' . $fixture['id'] . '-1700000000' . random_int(100000000, 999999999)), 409, 'unregistered reference'],
        ] as [$payload, $expectedStatus, $label]) {
            [$status] = $send($payload);
            check($status === $expectedStatus && $state($fixture) === $before, 'callback rejects ' . $label . ' without changing order, attempts or stock');
        }
        $other = $newOrder();
        $otherIssued = $initiate($other);
        // A reference identifies its persisted order; a separate query hint
        // must never retarget it to another customer's pending order.
        $cross = $callback($issued['oid']);
        $cross['order_id'] = $other['id'];
        [$status] = $send($cross);
        check($status === 200 && $state($other)['order']['payment_status'] === 'pending' && $stock($other) === 9,
            'callback order hints cannot retarget an issued reference to another order');
        $paid = $state($fixture);
        check($paid['order']['payment_status'] === 'paid' && $paid['stock'] === 9 && $paid['order']['inventory_released_at'] === null,
            'issued successful callback marks payment paid while preserving reserved stock');
        [$status] = $send($callback($issued['oid']));
        check($status === 200 && $state($fixture) === $paid, 'successful callback replay is idempotent');
        [$status] = $send($callback($issued['oid'], 'failed'));
        check($status === 409 && $state($fixture) === $paid, 'late failure cannot downgrade a paid order or release its stock');
        foreach ([['payment_status' => 'pending'], ['payment_status' => 'failed'], ['status' => 'cancelled']] as $fields) {
            check($conflicts(fn () => $service->adminUpdate($fixture['id'], $fields)) && $state($fixture) === $paid,
                'admin cannot downgrade or cancel a paid order');
        }

        $retryFixture = $newOrder();
        $first = $initiate($retryFixture);
        [$status] = $send($callback($first['oid'], 'failed'));
        $failed = $state($retryFixture);
        check($status === 200 && $failed['order']['payment_status'] === 'failed' && $failed['stock'] === 10
            && $failed['order']['inventory_released_at'] !== null, 'failed callback releases the reservation once');
        [$status] = $send($callback($first['oid'], 'failed'));
        check($status === 200 && $state($retryFixture) === $failed, 'failed callback replay does not release inventory twice');
        foreach ([['payment_status' => 'pending'], ['payment_status' => 'paid'], ['status' => 'shipped']] as $fields) {
            check($conflicts(fn () => $service->adminUpdate($retryFixture['id'], $fields)) && $state($retryFixture) === $failed,
                'admin cannot revive failed payment or fulfill released stock');
        }
        $second = $initiate($retryFixture);
        $retried = $state($retryFixture);
        check($second['oid'] !== $first['oid'] && count($retried['attempts']) === 2 && $retried['stock'] === 9
            && $retried['order']['payment_status'] === 'pending' && $retried['order']['inventory_released_at'] === null,
            'failed payment retry creates a fresh reference and reserves stock exactly once');
        [$status, , $body] = $send($callback($first['oid'], 'failed'));
        check($status === 200 && ($body['status'] ?? null) === 'received'
            && ($body['payment_status'] ?? null) === 'failed' && $state($retryFixture) === $retried,
            'stale failed-attempt replay acknowledges its completed outcome while preserving the current pending reservation');
        [$status] = $send($callback($first['oid'], 'paid'));
        check($status === 409 && $state($retryFixture) === $retried, 'late success from an earlier failed attempt cannot pay a newer attempt');
        [$status] = $send($callback($second['oid'], 'paid'));
        check($status === 200 && $state($retryFixture)['order']['payment_status'] === 'paid' && $stock($retryFixture) === 9,
            'the fresh retry reference can complete successfully');

        $cancelFixture = $newOrder();
        $cancelFirst = $initiate($cancelFixture);
        $send($callback($cancelFirst['oid'], 'failed'));
        $service->cancelOrder($cancelFixture['id']);
        $cancelled = $state($cancelFixture);
        check($cancelled['order']['status'] === 'cancelled' && $cancelled['stock'] === 10, 'cancelling an already-failed order records cancellation without another inventory release');
        $service->cancelOrder($cancelFixture['id']);
        check($state($cancelFixture) === $cancelled, 'repeated cancellation of an already-released order is idempotent');
        check($conflicts(fn () => $service->beginCardPaymentAttempt($cancelFixture['id'])) && $state($cancelFixture) === $cancelled,
            'cancelled orders cannot start another payment attempt');
        check($conflicts(fn () => $service->adminUpdate($cancelFixture['id'], ['status' => 'processing'])) && $state($cancelFixture) === $cancelled,
            'admin cannot reopen a cancelled order');

        $unavailable = $newOrder();
        $unavailableAttempt = $initiate($unavailable);
        $send($callback($unavailableAttempt['oid'], 'failed'));
        $pdo->prepare('UPDATE product_variants SET stock_quantity = 0 WHERE id = ?')->execute([$unavailable['variant']]);
        $unavailableBefore = $state($unavailable);
        [$status] = $request('POST', '/api/payments/initiate', ['order_id' => $unavailable['id'], 'lookup_token' => $unavailable['token']], $csrfHeaders);
        check($status === 409 && $state($unavailable) === $unavailableBefore, 'insufficient-stock retry leaves failed order and attempt history unchanged');

        $legacy = $newOrder(0);
        $legacyReference = 'LB-' . $legacy['id'] . '-1700000000';
        [$status] = $send($callback($legacyReference));
        $legacyAfter = $state($legacy);
        check($status === 200 && $legacyAfter['order']['payment_status'] === 'paid' && count($legacyAfter['attempts']) === 1
            && $legacyAfter['attempts'][0]['reference'] === $legacyReference && $legacyAfter['stock'] === 9,
            'legacy untracked orders can adopt their first valid signed callback reference');
        [$status] = $send($callback('LB-' . $legacy['id'] . '-1700000001'));
        check($status === 409 && $state($legacy) === $legacyAfter, 'legacy callback adoption does not allow a second unknown reference');

        $raceFixture = $newOrder();
        $raceAttempt = $service->beginCardPaymentAttempt($raceFixture['id']);
        $results = $race($raceFixture, [['operation' => 'paid', 'reference' => $raceAttempt['reference']], ['operation' => 'cancel']], 'Concurrent callback/cancel');
        $outcomes = array_column($results, 'outcome');
        sort($outcomes);
        $terminal = $state($raceFixture);
        check($outcomes === ['accepted', 'conflict'], 'concurrent successful callback and cancellation allow one terminal transition');
        check(($terminal['order']['payment_status'] === 'paid' && $terminal['order']['status'] !== 'cancelled'
                && $terminal['stock'] === 9 && $terminal['order']['inventory_released_at'] === null)
            || ($terminal['order']['status'] === 'cancelled' && $terminal['order']['payment_status'] !== 'paid'
                && $terminal['stock'] === 10 && $terminal['order']['inventory_released_at'] !== null),
            'concurrent callback/cancel preserves one coherent payment and stock outcome');

        $doubleRetry = $newOrder();
        $doubleFirst = $service->beginCardPaymentAttempt($doubleRetry['id']);
        $service->applyCardPaymentResult($doubleRetry['id'], $doubleFirst['reference'], 'failed', 'synthetic-first-failure');
        $results = $race($doubleRetry, [['operation' => 'retry'], ['operation' => 'retry']], 'Concurrent payment retries');
        $afterRetries = $state($doubleRetry);
        check(array_column($results, 'outcome') === ['accepted', 'accepted'] && count($afterRetries['attempts']) === 2
            && $afterRetries['attempts'][1]['status'] === 'pending' && $afterRetries['stock'] === 9
            && $afterRetries['order']['payment_status'] === 'pending' && $afterRetries['order']['inventory_released_at'] === null,
            'concurrent retries share one new pending attempt and one stock reservation');

        // Migration 023 must also work for existing order rows without replaying
        // any frozen migration or touching the application's database.
        if (strlen($scratchName) > 64) {
            throw new RuntimeException('Payment migration scratch name exceeds the engine limit.');
        }
        $pdo->exec("CREATE DATABASE `{$scratchName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $scratchCreated = true;
        $scratch = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$scratchName};charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $scratch->exec("CREATE TABLE orders LIKE `{$dbName}`.orders");
        $scratch->exec('ALTER TABLE orders DROP COLUMN payment_tracking_version');
        $legacyInsert = $scratch->prepare("INSERT INTO orders (total_amount, shipping_address, customer_name, phone, lookup_token, payment_method) VALUES ('25.00', 'Existing address', 'Existing order', '0600000000', ?, 'card')");
        $legacyInsert->execute([bin2hex(random_bytes(32))]);
        $migrationFiles = glob($repoRoot . '/database/migrations/023*.sql') ?: [];
        if (count($migrationFiles) !== 1) {
            throw new RuntimeException('Exactly one payment-attempt migration 023 is required.');
        }
        for ($attempt = 0; $attempt < 2; $attempt++) {
            foreach (App\Core\MigrationRunner::executableStatements((string) file_get_contents($migrationFiles[0])) as $sql) {
                $result = $scratch->query($sql);
                if ($result instanceof PDOStatement) {
                    $result->closeCursor();
                }
            }
        }
        $upgraded = $scratch->query('SELECT total_amount, customer_name, payment_tracking_version FROM orders')->fetch(PDO::FETCH_ASSOC);
        check(is_array($upgraded) && $upgraded['total_amount'] === '25.00' && $upgraded['customer_name'] === 'Existing order'
            && (int) $upgraded['payment_tracking_version'] === 0, 'migration 023 is idempotent and preserves existing orders as legacy untracked payments');
        $insertAttempt = $scratch->prepare("INSERT INTO payment_attempts (order_id, reference, amount, currency, status) VALUES (1, ?, '25.00', '504', 'pending')");
        $migrationReference = 'LB-1-' . bin2hex(random_bytes(16));
        $insertAttempt->execute([$migrationReference]);
        $unique = false;
        try {
            $insertAttempt->execute([$migrationReference]);
        } catch (PDOException $error) {
            $unique = (string) $error->getCode() === '23000';
        }
        check($unique, 'migration 023 enforces unique gateway attempt references');
        $scratch->exec('DELETE FROM orders WHERE id = 1');
        check((int) $scratch->query('SELECT COUNT(*) FROM payment_attempts')->fetchColumn() === 0, 'payment attempt foreign key cleans up only its deleted order history');
        $scratch = null;
        check(!App\Core\Database::get()->inTransaction(), 'payment success and conflict paths leave no transaction open');
    } finally {
        if ($scratchCreated) {
            $pdo->exec("DROP DATABASE IF EXISTS `{$scratchName}`");
        }
        foreach ($fixtureOrders as $id) {
            $pdo->prepare('DELETE FROM payment_attempts WHERE order_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$id]);
        }
        if ($productId > 0) {
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
        }
    }
})();
