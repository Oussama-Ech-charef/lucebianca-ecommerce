<?php

declare(strict_types=1);

/** Customer ownership/history and committed shipping notifications, no outbound mail. */
if (PHP_SAPI !== 'cli' || !defined('LB_API_TEST_RUNNER')) {
    http_response_code(404);
    exit;
}

(static function () use ($pdo, $dbName, $dbHost, $dbPort, $dbUser, $dbPass, $envFile, $repoRoot): void {
    $GLOBALS['lastRaw'] = '[order experience fixture omitted]';
    if (preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', $dbName) !== 1
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
        throw new RuntimeException('Order experience checks require the isolated database.');
    }
    require_once $repoRoot . '/api/src/autoload.php';
    App\Core\Env::load((string) $envFile);
    if (App\Core\Env::get('APP_ENV') !== 'testing' || App\Core\Env::get('RESEND_API_KEY', '') !== '') {
        throw new RuntimeException('Order experience checks require disabled external mail.');
    }
    $request = static function (string $method, string $path, ?array $body = null, array $headers = []): array {
        $response = httpRequest($method, $path, $body, $headers, true);
        $GLOBALS['lastRaw'] = '[order experience fixture omitted]';
        return $response;
    };
    $orders = new App\Repositories\OrderRepository();
    $settings = new App\Repositories\SettingsRepository();
    $previousToggle = $settings->get('notify_customer_shipping_update');
    $ids = [];
    $userIds = [];
    $productId = 0;
    $events = [];
    $observer = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4",
        $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $notifier = static function (App\Models\Order $order, string $recipient) use (&$events, $observer): void {
        $query = $observer->prepare('SELECT status FROM orders WHERE id = ?');
        $query->execute([$order->id]);
        $events[] = ['id' => $order->id, 'status' => $order->status, 'visible_status' => $query->fetchColumn(),
            'transaction' => App\Core\Database::get()->inTransaction(), 'recipient' => $recipient, 'items' => $order->items];
    };
    $service = new App\Services\OrderService(null, $notifier);
    $newOrder = static function (?int $userId = null, ?string $email = 'shipping-fixture@example.test') use ($orders, &$ids, &$variantId): int {
        $id = $orders->insertOrder(['total_amount' => '25.00', 'shipping_address' => 'Synthetic address',
            'city' => 'Test city', 'postal_code' => '00000', 'customer_name' => 'Shipping fixture',
            'phone' => '0699999999', 'email' => $email, 'payment_method' => 'cod'], $userId);
        $ids[] = $id;
        $orders->insertItem($id, $variantId, 1, '25.00');
        return $id;
    };
    try {
        $marker = bin2hex(random_bytes(8));
        $pdo->prepare("INSERT INTO products (name, slug, base_price, is_active) VALUES ('Order experience fixture', ?, '25.00', 1)")->execute(['order-experience-' . $marker]);
        $productId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO product_variants (product_id, size, color, sku, stock_quantity) VALUES (?, 'M', 'White', ?, 100)")->execute([$productId, 'EXP-' . $marker]);
        $variantId = (int) $pdo->lastInsertId();
        $settings->set('notify_customer_shipping_update', '1');
        $id = $newOrder();
        $service->adminUpdate($id, ['status' => 'processing']);
        check(count($events) === 1 && $events[0]['transaction'] === false && $events[0]['visible_status'] === 'processing'
            && count($events[0]['items']) === 1, 'shipping notification runs after the transition commits and receives full order items');
        $service->adminUpdate($id, ['status' => 'processing']);
        $service->adminUpdate($id, ['payment_status' => 'paid']);
        check(count($events) === 1, 'repeated fulfillment and payment-only edits do not repeat shipping notifications');
        try {
            $service->adminUpdate($id, ['status' => 'pending']);
            check(false, 'invalid reverse fulfillment transition is rejected before notification');
        } catch (App\Core\ConflictException) {
            check(count($events) === 1, 'invalid reverse fulfillment transition is rejected before notification');
        }
        $service->adminUpdate($id, ['status' => 'shipped']);
        $service->adminUpdate($id, ['status' => 'delivered']);
        check(array_column($events, 'status') === ['processing', 'shipped', 'delivered'], 'each meaningful forward shipping transition notifies once');
        $settings->set('notify_customer_shipping_update', '0');
        $disabled = $newOrder();
        $service->adminUpdate($disabled, ['status' => 'processing']);
        check(count($events) === 3 && $service->getOrder($disabled)?->status === 'processing', 'disabled shipping notification still commits the fulfillment change');
        $settings->set('notify_customer_shipping_update', '1');
        $failing = new App\Services\OrderService(null, static function (): void { throw new RuntimeException('Synthetic mail failure.'); });
        $failing->adminUpdate($disabled, ['status' => 'shipped']);
        check($failing->getOrder($disabled)?->status === 'shipped' && !App\Core\Database::get()->inTransaction(), 'notification failure cannot roll back or fail a committed shipping update');
        $missingEmail = $newOrder(null, null);
        $service->adminUpdate($missingEmail, ['status' => 'processing']);
        check(count($events) === 3, 'legacy guest orders without an email do not attempt a notification');

        foreach (['owner', 'other'] as $identity) {
            $pdo->prepare("INSERT INTO users (name, email, password_hash) VALUES ('Experience fixture', ?, ?)")
                ->execute([$identity . '-' . $marker . '@example.test', password_hash('Synthetic-test-only-password', PASSWORD_DEFAULT)]);
            $userIds[] = (int) $pdo->lastInsertId();
        }
        $ownedIds = [];
        for ($index = 0; $index < 13; $index++) $ownedIds[] = $newOrder($userIds[0], null);
        $service->adminUpdate($ownedIds[0], ['status' => 'processing']);
        check(count($events) === 4 && $events[3]['recipient'] === 'owner-' . $marker . '@example.test', 'legacy registered orders use the owning customer email when the order has none');
        $ownerHeaders = ['Authorization' => 'Bearer ' . App\Core\Auth::issue($userIds[0], 'user', 3600, null, 0)];
        $otherHeaders = ['Authorization' => 'Bearer ' . App\Core\Auth::issue($userIds[1], 'user', 3600, null, 0)];
        [$firstStatus, , $first] = $request('GET', '/api/account/orders?page=1&per_page=12', null, $ownerHeaders);
        [$secondStatus, , $second] = $request('GET', '/api/account/orders?page=2&per_page=12', null, $ownerHeaders);
        check($firstStatus === 200 && $secondStatus === 200 && count($first['data'] ?? []) === 12 && count($second['data'] ?? []) === 1
            && ($second['meta']['pages'] ?? 0) === 2 && ($second['meta']['total'] ?? 0) === 13
            && array_intersect(array_column($first['data'], 'id'), array_column($second['data'], 'id')) === [], 'customer history exposes all thirteen orders across stable non-overlapping pages');
        [$ownerStatus, , $detail] = $request('GET', '/api/orders/' . $ownedIds[0], null, $ownerHeaders);
        [$otherStatus] = $request('GET', '/api/orders/' . $ownedIds[0], null, $otherHeaders);
        [$guestStatus] = $request('GET', '/api/orders/' . $ownedIds[0]);
        check($ownerStatus === 200 && !isset($detail['data']['lookup_token']) && count($detail['data']['items'] ?? []) === 1
            && $otherStatus === 404 && $guestStatus === 404, 'authenticated detail navigation needs no URL token and preserves owner-only access');
        App\Core\Database::get()->beginTransaction();
        try {
            $service->adminUpdate($ownedIds[1], ['status' => 'processing']);
            check(false, 'shipping updates refuse an outer transaction that could delay or roll back notification commit');
        } catch (LogicException) {
            check(count($events) === 4, 'shipping updates refuse an outer transaction that could delay or roll back notification commit');
        } finally {
            App\Core\Database::get()->rollBack();
        }
    } finally {
        if (App\Core\Database::get()->inTransaction()) App\Core\Database::get()->rollBack();
        foreach ($ids as $id) {
            $pdo->prepare('DELETE FROM checkout_requests WHERE order_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$id]);
        }
        if ($productId > 0) $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
        foreach ($userIds as $userId) $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        if ($previousToggle === null) $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute(['notify_customer_shipping_update']);
        else $settings->set('notify_customer_shipping_update', $previousToggle);
        $GLOBALS['lastRaw'] = '[order experience fixture omitted]';
    }
})();
