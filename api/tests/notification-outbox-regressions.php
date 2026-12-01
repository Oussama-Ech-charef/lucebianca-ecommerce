<?php

declare(strict_types=1);

/**
 * Notification outbox integration regressions.
 *
 * Included by run-api-tests.php after the HTTP suites. Uses the isolated test
 * database, direct service instances (no provider network) and the real CLI
 * worker script. Fixture emails/tokens are never printed.
 */
if (PHP_SAPI !== 'cli' || !defined('LB_API_TEST_RUNNER')) {
    http_response_code(404);
    exit;
}

use App\Core\Env;
use App\Core\InvalidCredentialsException;
use App\Repositories\NotificationOutboxRepository;
use App\Repositories\OrderRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\EmailDeliveryException;
use App\Services\EmailService;
use App\Services\NotificationOutboxWorker;
use App\Services\NotificationSecretBox;
use App\Services\NotificationService;
use App\Services\OrderService;

(static function () use ($pdo, $dbName, $envFile, $repoRoot): void {
    $GLOBALS['lastRaw'] = '[notification fixture response omitted]';
    if (preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', $dbName) !== 1
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName
        || !is_file((string) $envFile)) {
        throw new RuntimeException('Notification tests require the isolated API database.');
    }
    require_once $repoRoot . '/api/src/autoload.php';
    Env::load((string) $envFile);
    if (Env::get('APP_ENV') !== 'testing' || Env::get('DB_NAME') !== $dbName
        || Env::get('RESEND_API_KEY', '') !== '') {
        throw new RuntimeException('Notification tests refuse a non-test environment.');
    }
    date_default_timezone_set((string) Env::get('APP_TIMEZONE', 'Africa/Casablanca'));

    $outbox = new NotificationOutboxRepository();
    $orders = new OrderRepository();
    $users = new UserRepository();
    $settings = new SettingsRepository();
    $secret = (string) Env::get('JWT_SECRET', '');
    $secretBox = new NotificationSecretBox($secret);
    $retentionDays = 30;
    $previousAdminEmail = getenv('ADMIN_EMAIL');
    putenv('ADMIN_EMAIL');

    $setSetting = static function (string $key, string $value) use ($settings): void {
        $settings->set($key, $value);
    };
    foreach (['notify_customer_order_confirmation', 'notify_admin_new_order', 'notify_admin_low_stock'] as $toggle) {
        $setSetting($toggle, '1');
    }
    $setSetting('store_email', 'admin@example.com');
    $setSetting('shipping_cost', '0.00');
    $setSetting('shipping_cities', '[{"city":"Casablanca","cost":"0.00"}]');
    $setSetting('free_shipping_threshold', '0.00');
    $pdo->exec('DELETE FROM notification_outbox');

    $clearOutbox = static function () use ($pdo): void {
        $pdo->exec('DELETE FROM notification_outbox');
    };
    $rowsForOrder = static function (int $orderId) use ($pdo): array {
        $query = $pdo->prepare(
            "SELECT * FROM notification_outbox WHERE aggregate_type = 'order' AND aggregate_id = ? ORDER BY id"
        );
        $query->execute([$orderId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    };
    $makeNotifications = static function (callable $handler, array &$requests) use ($secretBox): NotificationService {
        $email = new EmailService(static function (array $request) use ($handler, &$requests): array {
            $requests[] = $request;
            return $handler($request, count($requests) - 1);
        });
        return new NotificationService(
            $email,
            new SettingsRepository(),
            new NotificationOutboxRepository(),
            $secretBox,
            new OrderRepository(),
            new UserRepository()
        );
    };
    $runWorker = static function (NotificationService $notifications, int $batchSize = 50): array {
        $worker = new NotificationOutboxWorker(new NotificationOutboxRepository(), $notifications);
        return $worker->run($batchSize, 5, 60, 30, 8);
    };
    $idempotencyHeader = static function (array $headers): ?string {
        foreach ($headers as $header) {
            if (stripos($header, 'Idempotency-Key:') === 0) {
                return trim(substr($header, strlen('Idempotency-Key:')));
            }
        }
        return null;
    };
    $decodedRequest = static function (array $request): array {
        $decoded = json_decode((string) ($request['content'] ?? ''), true);
        return is_array($decoded) ? $decoded : [];
    };
    $newProductVariant = static function (string $prefix, int $stock = 5, string $price = '10.00') use ($pdo): array {
        $marker = bin2hex(random_bytes(8));
        $query = $pdo->prepare(
            "INSERT INTO products (name, slug, description, base_price, category_id, is_active)
             VALUES (?, ?, 'Notification fixture', ?, NULL, 1)"
        );
        $query->execute([$prefix . ' fixture', $prefix . '-' . $marker, $price]);
        $productId = (int) $pdo->lastInsertId();
        $query = $pdo->prepare(
            "INSERT INTO product_variants (product_id, size, color, sku, stock_quantity)
             VALUES (?, 'M', ?, ?, ?)"
        );
        $query->execute([$productId, 'C-' . $marker, strtoupper($prefix) . '-' . $marker, $stock]);
        return [$productId, (int) $pdo->lastInsertId(), $marker];
    };
    [, , $csrf] = httpRequest('GET', '/api/csrf-token');
    $csrfHeaders = ['X-CSRF-Token' => (string) ($csrf['csrf_token'] ?? '')];
    $quoteFor = static function (array $items) use ($csrfHeaders): array {
        [, , $cart] = httpRequest('POST', '/api/cart', ['items' => $items], $csrfHeaders, true);
        return is_array($cart['data']['quote'] ?? null) ? $cart['data']['quote'] : [];
    };
    $placeApiOrder = static function (array $customer, array $items, string $idempotencyKey) use ($csrfHeaders, $quoteFor): array {
        $quote = $quoteFor($items);
        $body = $customer + ['items' => $items, 'expected_quote' => $quote];
        return httpRequest(
            'POST',
            '/api/orders',
            $body,
            $csrfHeaders + ['Idempotency-Key' => $idempotencyKey],
            true
        );
    };

    $createdOrderIds = [];
    try {
        // --- A. Checkout enqueues without touching provider transport ------
        [, $slowVariantId] = $newProductVariant('notif-slow-checkout', 5, '12.00');
        $slowRequests = [];
        $slowNotifications = $makeNotifications(static function () use (&$slowRequests): array {
            // If checkout ever calls this transport, the test takes 3 seconds
            // and the explicit call-count assertion below fails.
            usleep(3000000);
            return ['status' => 200, 'body' => '{"id":"synthetic"}'];
        }, $slowRequests);
        $orderService = new OrderService(null, null, $slowNotifications);
        $slowLines = [['variant_id' => $slowVariantId, 'quantity' => 1]];
        $slowQuote = $orderService->quoteCart($slowLines, null, 'Casablanca');
        $slowStarted = microtime(true);
        $slowOrder = $orderService->placeOrder(
            'Slow Transport Fixture',
            '0600000001',
            'notif-slow-checkout@example.test',
            '1 Notification Street',
            'Casablanca',
            '20000',
            'cod',
            $slowLines,
            null,
            null,
            'notif-slow-' . bin2hex(random_bytes(8)),
            $slowQuote
        );
        $slowElapsed = microtime(true) - $slowStarted;
        $createdOrderIds[] = $slowOrder->id;
        check($slowElapsed < 2.5, 'Outbox: checkout returns without awaiting provider transport');
        check($slowRequests === [], 'Outbox: checkout performs no provider email call');
        $slowRows = $rowsForOrder($slowOrder->id);
        check(count($slowRows) === 3, 'Outbox: checkout commits customer/admin/low-stock intent atomically');
        $slowTypes = array_column($slowRows, 'event_type');
        sort($slowTypes);
        check($slowTypes === [
            NotificationService::EVENT_ADMIN_LOW_STOCK,
            NotificationService::EVENT_ADMIN_NEW_ORDER,
            NotificationService::EVENT_ORDER_CONFIRMATION,
        ], 'Outbox: checkout stores exactly the three intended event types');
        check(array_reduce($slowRows, static fn (bool $ok, array $row): bool => $ok
            && !str_contains((string) $row['payload'], 'notif-slow-checkout@example.test'), true),
            'Outbox: checkout payloads contain no raw recipient address');

        $lowStockRows = array_values(array_filter(
            $slowRows,
            static fn (array $row): bool => $row['event_type'] === NotificationService::EVENT_ADMIN_LOW_STOCK
        ));
        $lowStockPayload = json_decode((string) ($lowStockRows[0]['payload'] ?? ''), true);
        check(count($lowStockRows) === 1 && is_array($lowStockPayload['lines'] ?? null)
            && count($lowStockPayload['lines']) === 1,
            'Outbox: low-stock intent is aggregated per order, not per line');
        $clearOutbox();

        // --- B. Large order aggregation and replay deduplication -----------
        $bulkMarker = bin2hex(random_bytes(8));
        $query = $pdo->prepare(
            "INSERT INTO products (name, slug, description, base_price, category_id, is_active)
             VALUES ('Outbox bulk fixture', ?, 'Notification fixture', '10.00', NULL, 1)"
        );
        $query->execute(['outbox-bulk-' . $bulkMarker]);
        $bulkProductId = (int) $pdo->lastInsertId();
        $bulkItems = [];
        $bulkVariants = [];
        for ($index = 1; $index <= 50; $index++) {
            $query = $pdo->prepare(
                "INSERT INTO product_variants (product_id, size, color, sku, stock_quantity)
                 VALUES (?, 'M', ?, ?, 2)"
            );
            $query->execute([$bulkProductId, 'Bulk-' . $index . '-' . $bulkMarker, 'BULK-' . $bulkMarker . '-' . $index]);
            $variantId = (int) $pdo->lastInsertId();
            $bulkVariants[] = $variantId;
            $bulkItems[] = ['variant_id' => $variantId, 'quantity' => 1];
        }
        $bulkEmail = 'notif-bulk-' . $bulkMarker . '@example.test';
        $bulkKey = 'notif-bulk-' . bin2hex(random_bytes(8));
        [$bulkStatus, , $bulkResponse] = $placeApiOrder([
            'customer_name' => 'Bulk Notification Fixture',
            'phone' => '0600000002',
            'email' => $bulkEmail,
            'shipping_address' => '50 Notification Street',
            'city' => 'Casablanca',
            'postal_code' => '20000',
            'payment_method' => 'cod',
        ], $bulkItems, $bulkKey);
        $bulkOrderId = (int) ($bulkResponse['data']['id'] ?? 0);
        check($bulkStatus === 201 && $bulkOrderId > 0, 'Outbox: 50-line checkout succeeds');
        if ($bulkOrderId > 0) {
            $createdOrderIds[] = $bulkOrderId;
            $bulkRows = $rowsForOrder($bulkOrderId);
            check(count($bulkRows) === 3, 'Outbox: 50-line order creates three rows (not 52 provider calls)');
            $bulkLowStock = array_values(array_filter(
                $bulkRows,
                static fn (array $row): bool => $row['event_type'] === NotificationService::EVENT_ADMIN_LOW_STOCK
            ));
            $bulkLowPayload = json_decode((string) ($bulkLowStock[0]['payload'] ?? ''), true);
            check(count($bulkLowStock) === 1 && count($bulkLowPayload['lines'] ?? []) === 50,
                'Outbox: 50 low-stock variants become one aggregated message');
            check(array_reduce($bulkRows, static fn (bool $ok, array $row): bool => $ok
                && !str_contains((string) $row['payload'], $bulkEmail), true),
                'Outbox: aggregated payloads contain no raw recipient address');

            [$replayStatus, , $replayResponse] = $placeApiOrder([
                'customer_name' => 'Bulk Notification Fixture',
                'phone' => '0600000002',
                'email' => $bulkEmail,
                'shipping_address' => '50 Notification Street',
                'city' => 'Casablanca',
                'postal_code' => '20000',
                'payment_method' => 'cod',
            ], $bulkItems, $bulkKey);
            check($replayStatus === 201 && (int) ($replayResponse['data']['id'] ?? 0) === $bulkOrderId,
                'Outbox: checkout replay returns the original order');
            check(count($rowsForOrder($bulkOrderId)) === 3, 'Outbox: checkout replay creates no duplicate intent');
        }

        // A disabled customer toggle suppresses enqueue (but admin intent is
        // still recorded independently).
        $setSetting('notify_customer_order_confirmation', '0');
        try {
            [, $disabledVariantId] = $newProductVariant('notif-disabled-checkout', 3, '11.00');
            [$disabledStatus, , $disabledResponse] = $placeApiOrder([
                'customer_name' => 'Disabled Toggle Fixture',
                'phone' => '0600000003',
                'email' => 'notif-disabled-' . bin2hex(random_bytes(6)) . '@example.test',
                'shipping_address' => '2 Notification Street',
                'city' => 'Casablanca',
                'postal_code' => '20000',
                'payment_method' => 'cod',
            ], [['variant_id' => $disabledVariantId, 'quantity' => 1]], 'notif-disabled-' . bin2hex(random_bytes(8)));
            $disabledOrderId = (int) ($disabledResponse['data']['id'] ?? 0);
            $disabledRows = $disabledOrderId > 0 ? $rowsForOrder($disabledOrderId) : [];
            $disabledTypes = array_column($disabledRows, 'event_type');
            check($disabledStatus === 201, 'Outbox: order succeeds while customer email is disabled');
            check(!in_array(NotificationService::EVENT_ORDER_CONFIRMATION, $disabledTypes, true),
                'Outbox: disabled customer toggle records no customer intent');
            check(in_array(NotificationService::EVENT_ADMIN_NEW_ORDER, $disabledTypes, true),
                'Outbox: independent admin toggle remains recorded');
        } finally {
            $setSetting('notify_customer_order_confirmation', '1');
        }

        // --- C. Rollback removes order, stock change and intent ------------
        [, $rollbackVariantId] = $newProductVariant('notif-rollback-checkout', 3, '9.00');
        $rollbackEmail = 'notif-rollback-' . bin2hex(random_bytes(6)) . '@example.test';
        $rollbackKey = 'notif-rollback-' . bin2hex(random_bytes(8));
        $outboxBeforeRollback = (int) $pdo->query('SELECT COUNT(*) FROM notification_outbox')->fetchColumn();
        $trigger = 'lb_notif_reject_' . bin2hex(random_bytes(5));
        $triggerCreated = false;
        try {
            $pdo->exec("CREATE TRIGGER `{$trigger}` BEFORE INSERT ON notification_outbox FOR EACH ROW
                BEGIN
                    IF NEW.event_type LIKE 'checkout.%' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Notification fixture rejects enqueue';
                    END IF;
                END");
            $triggerCreated = true;
            [$rollbackStatus] = $placeApiOrder([
                'customer_name' => 'Rollback Notification Fixture',
                'phone' => '0600000004',
                'email' => $rollbackEmail,
                'shipping_address' => '3 Notification Street',
                'city' => 'Casablanca',
                'postal_code' => '20000',
                'payment_method' => 'cod',
            ], [['variant_id' => $rollbackVariantId, 'quantity' => 1]], $rollbackKey);
            check($rollbackStatus >= 500, 'Outbox: enqueue failure fails checkout instead of losing intent');
        } finally {
            if ($triggerCreated) {
                $pdo->exec("DROP TRIGGER IF EXISTS `{$trigger}`");
            }
        }
        $query = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE email = ?');
        $query->execute([$rollbackEmail]);
        check((int) $query->fetchColumn() === 0, 'Outbox: failed enqueue rolls the order back');
        $query = $pdo->prepare('SELECT stock_quantity FROM product_variants WHERE id = ?');
        $query->execute([$rollbackVariantId]);
        check((int) $query->fetchColumn() === 3, 'Outbox: failed enqueue rolls stock decrement back');
        check((int) $pdo->query('SELECT COUNT(*) FROM notification_outbox')->fetchColumn() === $outboxBeforeRollback,
            'Outbox: failed transaction leaves no sendable event');

        [$rollbackRetryStatus, , $rollbackRetry] = $placeApiOrder([
            'customer_name' => 'Rollback Notification Fixture',
            'phone' => '0600000004',
            'email' => $rollbackEmail,
            'shipping_address' => '3 Notification Street',
            'city' => 'Casablanca',
            'postal_code' => '20000',
            'payment_method' => 'cod',
        ], [['variant_id' => $rollbackVariantId, 'quantity' => 1]], $rollbackKey);
        $rollbackRetryId = (int) ($rollbackRetry['data']['id'] ?? 0);
        check($rollbackRetryStatus === 201 && $rollbackRetryId > 0,
            'Outbox: same checkout key succeeds after the enqueue fault is removed');
        if ($rollbackRetryId > 0) {
            $createdOrderIds[] = $rollbackRetryId;
            check(count($rowsForOrder($rollbackRetryId)) === 3,
                'Outbox: retried checkout commits its three intent rows');
        }
        $clearOutbox();

        // --- D. Worker success, idempotent retry, ambiguity, dead letters ---
        $workerOrderId = $bulkOrderId > 0 ? $bulkOrderId : $slowOrder->id;
        $enqueueOrderEvent = static function (string $eventType, ?string $expiresAt = null, ?string $seed = null) use ($outbox, $workerOrderId): string {
            $dedupe = hash('sha256', 'notification-test:' . $eventType . ':' . ($seed ?? bin2hex(random_bytes(8))));
            $outbox->enqueue([
                'dedupe_key' => $dedupe,
                'event_type' => $eventType,
                'aggregate_type' => 'order',
                'aggregate_id' => $workerOrderId,
                'payload' => json_encode(['order_id' => $workerOrderId], JSON_THROW_ON_ERROR),
                'available_at' => gmdate('Y-m-d H:i:s'),
                'expires_at' => $expiresAt ?? gmdate('Y-m-d H:i:s', time() + 3600),
            ]);
            return $dedupe;
        };

        $clearOutbox();
        $retryRequests = [];
        $retryNotifications = $makeNotifications(static function (array $request, int $index): array {
            return $index === 0 ? ['status' => 500, 'body' => '{}'] : ['status' => 200, 'body' => '{"id":"synthetic"}'];
        }, $retryRequests);
        $retryDedupe = $enqueueOrderEvent(NotificationService::EVENT_ORDER_CONFIRMATION, null, 'retry');
        $retryStats = $runWorker($retryNotifications);
        $retryRow = $outbox->findByDedupeKey($retryDedupe);
        check($retryStats['retried'] === 1 && $retryStats['dead'] === 0, 'Worker: 5xx is scheduled for retry');
        check($retryRow !== null && $retryRow['status'] === 'pending'
            && (int) $retryRow['attempts'] === 1 && $retryRow['last_error'] === 'provider_unavailable',
            'Worker: ambiguous provider failure is recorded without a terminal outcome');
        $pdo->exec("UPDATE notification_outbox SET available_at = '2000-01-01 00:00:00' WHERE id = " . (int) $retryRow['id']);
        $retryStats = $runWorker($retryNotifications);
        $retryRow = $outbox->findByDedupeKey($retryDedupe);
        check($retryStats['delivered'] === 1, 'Worker: retried row delivers on the next run');
        check($retryRow !== null && $retryRow['status'] === 'completed' && $retryRow['payload'] === null
            && (int) $retryRow['attempts'] === 2, 'Worker: completion clears payload and records attempts');
        check(count($retryRequests) === 2, 'Worker: retry performs exactly one additional provider call');
        $retryKeys = array_values(array_filter(array_map($idempotencyHeader, array_column($retryRequests, 'headers'))));
        check(count($retryKeys) === 2 && $retryKeys[0] === $retryKeys[1]
            && preg_match('/^lb_[a-f0-9]{64}$/D', $retryKeys[0]) === 1,
            'Worker: retries reuse one provider idempotency key');

        $clearOutbox();
        $timeoutRequests = [];
        $timeoutNotifications = $makeNotifications(static fn (): array => ['status' => 0, 'body' => false], $timeoutRequests);
        $timeoutDedupe = $enqueueOrderEvent(NotificationService::EVENT_ORDER_CONFIRMATION, null, 'timeout');
        $timeoutStats = $runWorker($timeoutNotifications);
        $timeoutRow = $outbox->findByDedupeKey($timeoutDedupe);
        check($timeoutStats['retried'] === 1 && $timeoutRow !== null && $timeoutRow['status'] === 'pending'
            && $timeoutRow['last_error'] === 'transport_unavailable',
            'Worker: transport timeout is retryable and preserves intent');
        check(count($timeoutRequests) === 1, 'Worker: ambiguous timeout does not fan out extra sends');

        $clearOutbox();
        $permanentRequests = [];
        $permanentNotifications = $makeNotifications(static fn (): array => ['status' => 400, 'body' => '{}'], $permanentRequests);
        $permanentDedupe = $enqueueOrderEvent(NotificationService::EVENT_ORDER_CONFIRMATION, null, 'permanent');
        $permanentStats = $runWorker($permanentNotifications);
        $permanentRow = $outbox->findByDedupeKey($permanentDedupe);
        check($permanentStats['dead'] === 1, 'Worker: permanent provider rejection is dead-lettered');
        check($permanentRow !== null && $permanentRow['status'] === 'dead'
            && $permanentRow['last_error'] === 'provider_rejected' && $permanentRow['payload'] === null,
            'Worker: dead-letter row records a short code and clears payload');

        $clearOutbox();
        $attemptsRequests = [];
        $attemptsNotifications = $makeNotifications(static fn (): array => ['status' => 500, 'body' => '{}'], $attemptsRequests);
        $attemptsDedupe = $enqueueOrderEvent(NotificationService::EVENT_ORDER_CONFIRMATION, null, 'attempts');
        $attemptsRow = $outbox->findByDedupeKey($attemptsDedupe);
        $pdo->exec('UPDATE notification_outbox SET attempts = 7 WHERE id = ' . (int) $attemptsRow['id']);
        $attemptsStats = $runWorker($attemptsNotifications);
        $attemptsRow = $outbox->findByDedupeKey($attemptsDedupe);
        check($attemptsStats['dead'] === 1 && count($attemptsRequests) === 1,
            'Worker: eighth failed attempt moves the row to dead-letter');
        check($attemptsRow !== null && (int) $attemptsRow['attempts'] === 8 && $attemptsRow['status'] === 'dead',
            'Worker: attempt ceiling is enforced exactly once');

        $clearOutbox();
        $crashRequests = [];
        $crashNotifications = $makeNotifications(static fn (): array => ['status' => 200, 'body' => '{"id":"synthetic"}'], $crashRequests);
        $crashDedupe = $enqueueOrderEvent(NotificationService::EVENT_ORDER_CONFIRMATION, null, 'crash');
        $claimed = $outbox->claimDue(10, 'notification-test-crashed', 60);
        check(count($claimed) === 1, 'Worker: a row can be claimed before a simulated crash');
        $pdo->exec("UPDATE notification_outbox SET locked_until = '2000-01-01 00:00:00' WHERE id = " . (int) $claimed[0]['id']);
        $crashStats = $runWorker($crashNotifications);
        $crashRow = $outbox->findByDedupeKey($crashDedupe);
        check($crashStats['delivered'] === 1 && count($crashRequests) === 1,
            'Worker: expired lease is recovered after a crash');
        check($crashRow !== null && $crashRow['status'] === 'completed' && (int) $crashRow['attempts'] === 2,
            'Worker: recovered row retains its retry attempt count');

        $clearOutbox();
        $toggleRequests = [];
        $toggleNotifications = $makeNotifications(static fn (): array => ['status' => 200, 'body' => '{}'], $toggleRequests);
        $toggleDedupe = $enqueueOrderEvent(NotificationService::EVENT_ORDER_CONFIRMATION, null, 'toggle');
        $setSetting('notify_customer_order_confirmation', '0');
        try {
            $toggleStats = $runWorker($toggleNotifications);
            $toggleRow = $outbox->findByDedupeKey($toggleDedupe);
            check($toggleStats['suppressed'] === 1 && $toggleRequests === [],
                'Worker: disabled toggle suppresses at delivery without provider traffic');
            check($toggleRow !== null && $toggleRow['status'] === 'suppressed'
                && $toggleRow['last_error'] === 'toggle_disabled' && $toggleRow['payload'] === null,
                'Worker: suppressed rows are terminal, coded and payload-free');
        } finally {
            $setSetting('notify_customer_order_confirmation', '1');
        }

        $clearOutbox();
        $missingRequests = [];
        $missingNotifications = $makeNotifications(static fn (): array => ['status' => 200, 'body' => '{}'], $missingRequests);
        $missingDedupe = $enqueueOrderEvent(NotificationService::EVENT_ADMIN_NEW_ORDER, null, 'missing-admin');
        $settings->delete('store_email');
        $settings->delete('admin_email');
        try {
            $missingStats = $runWorker($missingNotifications);
            $missingRow = $outbox->findByDedupeKey($missingDedupe);
            check($missingStats['suppressed'] === 1 && $missingRequests === [],
                'Worker: missing admin recipient suppresses without a provider call');
            check($missingRow !== null && $missingRow['last_error'] === 'recipient_missing',
                'Worker: missing recipient records a stable suppression code');
        } finally {
            $setSetting('store_email', 'admin@example.com');
        }

        $clearOutbox();
        $expiredRequests = [];
        $expiredNotifications = $makeNotifications(static fn (): array => ['status' => 200, 'body' => '{}'], $expiredRequests);
        $expiredDedupe = $enqueueOrderEvent(
            NotificationService::EVENT_ORDER_CONFIRMATION,
            gmdate('Y-m-d H:i:s', time() - 60),
            'expired'
        );
        $expiredStats = $runWorker($expiredNotifications);
        $expiredRow = $outbox->findByDedupeKey($expiredDedupe);
        check($expiredStats['expired'] === 1 && $expiredRequests === [],
            'Worker: expired intent is never sent');
        check($expiredRow !== null && $expiredRow['status'] === 'dead'
            && $expiredRow['last_error'] === 'expired' && $expiredRow['payload'] === null,
            'Worker: expired intent is terminal and payload-free');

        $clearOutbox();
        $retentionDedupe = $enqueueOrderEvent(NotificationService::EVENT_ORDER_CONFIRMATION, null, 'retention');
        $retentionClaim = $outbox->claimDue(10, 'notification-test-retention', 60);
        $outbox->markCompleted((int) $retentionClaim[0]['id'], 'notification-test-retention');
        $pdo->exec("UPDATE notification_outbox SET completed_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 31 DAY) WHERE id = "
            . (int) $retentionClaim[0]['id']);
        $retentionRequests = [];
        $retentionStats = $runWorker($makeNotifications(static fn (): array => ['status' => 200, 'body' => '{}'], $retentionRequests));
        check($retentionStats['cleaned'] >= 1 && $outbox->findByDedupeKey($retentionDedupe) === null,
            'Worker: terminal rows are deleted after the 30-day retention window');

        // --- E. Reset payload secrecy, cooldown and supersession -----------
        $clearOutbox();
        $resetEmail = 'notif-reset-cooldown-' . bin2hex(random_bytes(6)) . '@example.test';
        $resetUserId = $users->create('Reset Cooldown Fixture', $resetEmail, password_hash('OriginalResetPass123!', PASSWORD_DEFAULT), null, null, true);
        $resetRequests = [];
        $resetNotifications = $makeNotifications(static function () use (&$resetRequests): array {
            usleep(3000000);
            return ['status' => 200, 'body' => '{"id":"synthetic"}'];
        }, $resetRequests);
        $resetAuth = new AuthService(null, $resetNotifications);
        $resetStarted = microtime(true);
        $resetAuth->requestPasswordReset($resetEmail);
        $resetElapsed = microtime(true) - $resetStarted;
        check($resetElapsed < 2.5 && $resetRequests === [],
            'Reset: request returns without awaiting provider transport');
        $resetRow = $users->findById($resetUserId);
        check($resetRow?->passwordResetHash !== null && $resetRow?->passwordResetIssuedAt !== null,
            'Reset: first request commits hash and cooldown anchor');
        $query = $pdo->prepare("SELECT * FROM notification_outbox WHERE aggregate_type = 'user' AND aggregate_id = ? ORDER BY id");
        $query->execute([$resetUserId]);
        $resetEvents = $query->fetchAll(PDO::FETCH_ASSOC);
        check(count($resetEvents) === 1 && $resetEvents[0]['event_type'] === NotificationService::EVENT_PASSWORD_RESET,
            'Reset: first request commits one encrypted delivery intent');
        $storedResetPayload = (string) ($resetEvents[0]['payload'] ?? '');
        check(!str_contains($storedResetPayload, $resetEmail) && !str_contains($storedResetPayload, 'token'),
            'Reset: queued payload contains no recipient or token field');
        $decryptedReset = json_decode($secretBox->decrypt((string) (json_decode($storedResetPayload, true)['secret'] ?? '')), true);
        $firstToken = (string) ($decryptedReset['token'] ?? '');
        check(preg_match('/^[a-f0-9]{64}$/D', $firstToken) === 1
            && hash('sha256', $firstToken) === $resetRow->passwordResetHash,
            'Reset: ciphertext round-trips to the exact single-use token');
        $firstHash = (string) $resetRow->passwordResetHash;
        $firstIssuedAt = (string) $resetRow->passwordResetIssuedAt;

        $resetAuth->requestPasswordReset($resetEmail);
        $resetRow = $users->findById($resetUserId);
        $query->execute([$resetUserId]);
        $resetEventsAfterRepeat = $query->fetchAll(PDO::FETCH_ASSOC);
        check($resetRow?->passwordResetHash === $firstHash && $resetRow?->passwordResetIssuedAt === $firstIssuedAt,
            'Reset: request inside cooldown does not replace the usable link');
        check(count($resetEventsAfterRepeat) === 1,
            'Reset: request inside cooldown enqueues no additional message');

        $pdo->prepare('UPDATE users SET password_reset_issued_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 899), $resetUserId]);
        $resetAuth->requestPasswordReset($resetEmail);
        $resetRow = $users->findById($resetUserId);
        $query->execute([$resetUserId]);
        check($resetRow?->passwordResetHash === $firstHash && count($query->fetchAll(PDO::FETCH_ASSOC)) === 1,
            'Reset: cooldown boundary at 899 seconds still suppresses replacement');

        $pdo->prepare('UPDATE users SET password_reset_issued_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 901), $resetUserId]);
        $resetAuth->requestPasswordReset($resetEmail);
        $resetRow = $users->findById($resetUserId);
        $query->execute([$resetUserId]);
        $resetEventsAfterCooldown = $query->fetchAll(PDO::FETCH_ASSOC);
        check($resetRow?->passwordResetHash !== null && $resetRow->passwordResetHash !== $firstHash,
            'Reset: request after cooldown issues a replacement token');
        check(count($resetEventsAfterCooldown) === 2,
            'Reset: request after cooldown enqueues one new delivery intent');
        $secondEvent = $resetEventsAfterCooldown[1] ?? [];
        $secondDecoded = json_decode($secretBox->decrypt((string) (json_decode((string) ($secondEvent['payload'] ?? ''), true)['secret'] ?? '')), true);
        $secondToken = (string) ($secondDecoded['token'] ?? '');

        $resetDeliveryRequests = [];
        $resetDeliveryNotifications = $makeNotifications(static fn (): array => ['status' => 200, 'body' => '{"id":"synthetic"}'], $resetDeliveryRequests);
        $resetWorkerStats = $runWorker($resetDeliveryNotifications);
        check($resetWorkerStats['suppressed'] === 1 && $resetWorkerStats['delivered'] === 1,
            'Reset: superseded intent is suppressed while the current link is delivered');
        check(count($resetDeliveryRequests) === 1, 'Reset: only the current link reaches the provider');
        $sentBody = (string) ($resetDeliveryRequests[0]['content'] ?? '');
        check(str_contains($sentBody, $secondToken) && !str_contains($sentBody, $firstToken),
            'Reset: delivered message carries the current token, not the superseded one');
        check(str_contains($sentBody, $resetEmail),
            'Reset: delivered message is addressed to the fixture recipient');
        $query->execute([$resetUserId]);
        $deliveredEvents = $query->fetchAll(PDO::FETCH_ASSOC);
        check($deliveredEvents[0]['status'] === 'suppressed'
            && $deliveredEvents[0]['last_error'] === 'reset_superseded'
            && $deliveredEvents[0]['payload'] === null
            && $deliveredEvents[1]['status'] === 'completed'
            && $deliveredEvents[1]['payload'] === null,
            'Reset: both terminal outcomes are recorded without retained ciphertext');

        $resetAuth->resetPassword($secondToken, 'ReplacementResetPass456!');
        $resetAuth->requestPasswordReset($resetEmail);
        $query->execute([$resetUserId]);
        check(count($query->fetchAll(PDO::FETCH_ASSOC)) === 2,
            'Reset: successful use keeps the recipient cooldown effective');
        $replayRejected = false;
        try {
            $resetAuth->resetPassword($secondToken, 'AnotherResetPass789!');
        } catch (InvalidCredentialsException) {
            $replayRejected = true;
        }
        check($replayRejected, 'Reset: consumed token remains single-use');

        $clearOutbox();
        $expiredResetEmail = 'notif-reset-expired-' . bin2hex(random_bytes(6)) . '@example.test';
        $expiredResetId = $users->create('Reset Expired Fixture', $expiredResetEmail, password_hash('OriginalResetPass123!', PASSWORD_DEFAULT), null, null, true);
        $expiredResetRequests = [];
        $expiredResetAuth = new AuthService(null, $makeNotifications(static fn (): array => ['status' => 200, 'body' => '{}'], $expiredResetRequests));
        $expiredResetAuth->requestPasswordReset($expiredResetEmail);
        $pdo->prepare('UPDATE users SET password_reset_expires_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 60), $expiredResetId]);
        $expiredResetDeliveryRequests = [];
        $expiredResetStats = $runWorker($makeNotifications(
            static fn (): array => ['status' => 200, 'body' => '{}'],
            $expiredResetDeliveryRequests
        ));
        check($expiredResetStats['suppressed'] === 1 && $expiredResetRequests === [],
            'Reset: expired account token suppresses queued delivery');
        $query = $pdo->prepare('SELECT status, last_error FROM notification_outbox WHERE aggregate_type = ? AND aggregate_id = ?');
        $query->execute(['user', $expiredResetId]);
        $expiredResetRow = $query->fetch(PDO::FETCH_ASSOC);
        check(is_array($expiredResetRow) && $expiredResetRow['status'] === 'suppressed'
            && $expiredResetRow['last_error'] === 'reset_expired',
            'Reset: expiry suppression is recorded as a stable terminal code');

        $clearOutbox();
        $unknownEmail = 'notif-reset-unknown-' . bin2hex(random_bytes(6)) . '@example.test';
        $unknownStarted = microtime(true);
        $resetAuth->requestPasswordReset($unknownEmail);
        $unknownElapsed = microtime(true) - $unknownStarted;
        check($unknownElapsed < 2.5, 'Reset: unknown recipient response does not await provider transport');
        check((int) $pdo->query('SELECT COUNT(*) FROM notification_outbox')->fetchColumn() === 0,
            'Reset: unknown recipient creates no delivery intent');

        // --- F. CLI worker: lock, config, and dead-letter exit --------------
        $clearOutbox();
        $runNotificationScript = static function (array $arguments) use ($repoRoot, $envFile): array {
            $process = proc_open(
                array_merge([PHP_BINARY, $repoRoot . '/api/scripts/process-notifications.php'], $arguments),
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $repoRoot,
                array_merge(getenv() ?: [], ['LB_TEST_ENV_FILE' => (string) $envFile])
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start the notification worker.');
            }
            fclose($pipes[0]);
            $output = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            return [proc_close($process), $output, $errors];
        };

        [$workerCode, $workerOut, $workerErr] = $runNotificationScript([]);
        check($workerCode === 0 && str_contains($workerOut, 'No due notifications') && $workerErr === '',
            'CLI worker: empty queue exits cleanly');

        [$invalidCode] = $runNotificationScript(['--batch-size=0']);
        check($invalidCode === 2, 'CLI worker: invalid configuration exits 2');

        $lockName = 'lb-notifications:' . substr(hash('sha256', $dbName), 0, 44);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$lockName]);
        $lockAcquired = (int) $lock->fetchColumn() === 1;
        try {
            [$lockedCode, $lockedOut] = $runNotificationScript([]);
            check($lockAcquired && $lockedCode === 0 && str_contains($lockedOut, 'Another notification worker'),
                'CLI worker: advisory lock prevents overlapping runs');
        } finally {
            if ($lockAcquired) {
                $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $release->execute([$lockName]);
                $release->closeCursor();
            }
        }

        $deadDedupe = $enqueueOrderEvent(NotificationService::EVENT_ORDER_CONFIRMATION, null, 'cli-dead');
        [$deadCode, $deadOut, $deadErr] = $runNotificationScript(['--batch-size=1']);
        $deadRow = $outbox->findByDedupeKey($deadDedupe);
        check($deadCode === 1 && str_contains($deadOut, 'dead 1')
            && is_array($deadRow) && $deadRow['status'] === 'dead',
            'CLI worker: permanent send failure exits non-zero after dead-lettering');
        check(!str_contains($deadOut . $deadErr, (string) $bulkEmail)
            && !str_contains($deadOut . $deadErr, 'reset-password?token='),
            'CLI worker: output never exposes recipients or reset links');
        $clearOutbox();
    } finally {
        if ($previousAdminEmail !== false) {
            putenv('ADMIN_EMAIL=' . $previousAdminEmail);
        }
        $setSetting('notify_customer_order_confirmation', '1');
        $setSetting('notify_admin_new_order', '1');
        $setSetting('notify_admin_low_stock', '1');
        $setSetting('store_email', 'admin@example.com');
    }
})();
