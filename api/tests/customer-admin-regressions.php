<?php

declare(strict_types=1);

/** Admin customer detail exposes complete history without an unbounded list. */
if (PHP_SAPI !== 'cli' || !defined('LB_API_TEST_RUNNER')) {
    http_response_code(404);
    exit;
}

(static function () use ($pdo, $dbName, $envFile, $repoRoot): void {
    $GLOBALS['lastRaw'] = '[admin customer fixture omitted]';
    if (preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', $dbName) !== 1
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
        throw new RuntimeException('Admin customer checks require the isolated API database.');
    }
    require_once $repoRoot . '/api/src/autoload.php';
    App\Core\Env::load((string) $envFile);
    if (App\Core\Env::get('APP_ENV') !== 'testing' || App\Core\Env::get('DB_NAME') !== $dbName) {
        throw new RuntimeException('Admin customer checks refuse a non-test service environment.');
    }
    $request = static function (string $path, array $headers = []): array {
        $response = httpRequest('GET', $path, null, $headers, true);
        $GLOBALS['lastRaw'] = '[admin customer fixture omitted]';
        return $response;
    };
    $userIds = [];
    $orderIds = [];
    $adminId = 0;
    try {
        $marker = bin2hex(random_bytes(8));
        $password = 'SyntheticAdminHistory123!';
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $adminEmail = 'history-admin-' . $marker . '@example.test';
        $pdo->prepare("INSERT INTO admins (name, email, password_hash, role) VALUES ('History admin fixture', ?, ?, 'admin')")
            ->execute([$adminEmail, $passwordHash]);
        $adminId = (int) $pdo->lastInsertId();
        $session = (new App\Services\AdminAuthService())->login($adminEmail, $password);
        $headers = ['Authorization' => 'Bearer ' . $session['token']];
        foreach (['owner', 'other', 'empty'] as $identity) {
            $pdo->prepare("INSERT INTO users (name, email, password_hash) VALUES ('History customer fixture', ?, ?)")
                ->execute([$identity . '-history-' . $marker . '@example.test', $passwordHash]);
            $userIds[$identity] = (int) $pdo->lastInsertId();
        }
        $insert = $pdo->prepare("INSERT INTO orders
            (user_id, total_amount, shipping_address, customer_name, phone, email, lookup_token, payment_method)
            VALUES (?, '25.00', 'Synthetic history address', 'History customer fixture', '0699999997', ?, ?, 'cod')");
        $ownedIds = [];
        for ($index = 0; $index < 105; $index++) {
            $insert->execute([$userIds['owner'], 'owner-history-' . $marker . '@example.test', bin2hex(random_bytes(32))]);
            $ownedIds[] = $orderIds[] = (int) $pdo->lastInsertId();
        }
        $insert->execute([$userIds['other'], 'other-history-' . $marker . '@example.test', bin2hex(random_bytes(32))]);
        $foreignId = $orderIds[] = (int) $pdo->lastInsertId();
        $base = '/api/admin/customers/' . $userIds['owner'];
        [$status, , $default] = $request($base, $headers);
        check($status === 200 && count($default['data']['orders'] ?? []) === 100
            && ($default['data']['orders_meta'] ?? null) === ['page' => 1, 'per_page' => 100, 'total' => 105, 'pages' => 2],
            'admin customer detail preserves its 100-order default and exposes the complete history total');
        [$firstStatus, , $first] = $request($base . '?orders_page=1&orders_per_page=1000', $headers);
        [$secondStatus, , $second] = $request($base . '?orders_page=2&orders_per_page=100', $headers);
        $firstIds = array_column($first['data']['orders'] ?? [], 'id');
        $secondIds = array_column($second['data']['orders'] ?? [], 'id');
        check($firstStatus === 200 && $secondStatus === 200 && count($firstIds) === 100 && count($secondIds) === 5
            && ($first['data']['orders_meta']['per_page'] ?? 0) === 100
            && ($second['data']['orders_meta'] ?? null) === ['page' => 2, 'per_page' => 100, 'total' => 105, 'pages' => 2],
            'admin customer history caps page size and exposes the orders beyond the original first hundred');
        $expected = array_reverse($ownedIds);
        check(array_merge($firstIds, $secondIds) === $expected && array_intersect($firstIds, $secondIds) === []
            && !in_array($foreignId, array_merge($firstIds, $secondIds), true),
            'admin customer history has stable non-overlapping pages scoped to the selected customer');
        [$status, , $small] = $request($base . '?orders_page=9&orders_per_page=12', $headers);
        check($status === 200 && count($small['data']['orders'] ?? []) === 9
            && ($small['data']['orders_meta'] ?? null) === ['page' => 9, 'per_page' => 12, 'total' => 105, 'pages' => 9],
            'admin customer history supports explicit twelve-order frontend pages through the final page');
        [$status, , $beyond] = $request($base . '?orders_page=3&orders_per_page=100', $headers);
        check($status === 200 && ($beyond['data']['orders'] ?? null) === []
            && ($beyond['data']['orders_meta']['total'] ?? 0) === 105, 'an admin history page beyond the end returns an empty list with its total');
        [$status, , $empty] = $request('/api/admin/customers/' . $userIds['empty'] . '?orders_per_page=12', $headers);
        check($status === 200 && ($empty['data']['orders'] ?? null) === []
            && ($empty['data']['orders_meta'] ?? null) === ['page' => 1, 'per_page' => 12, 'total' => 0, 'pages' => 0],
            'customers without orders receive explicit empty-history pagination metadata');
        [$anonymousStatus] = $request($base);
        [$customerStatus] = $request($base, ['Authorization' => 'Bearer ' . App\Core\Auth::issue($userIds['owner'], 'user', 3600, null, 0)]);
        check($anonymousStatus === 401 && $customerStatus === 403, 'admin customer history remains protected against anonymous and customer-role access');
        [$status] = $request('/api/admin/customers/0', $headers);
        check($status === 404, 'admin customer pagination preserves the missing-customer response');
    } finally {
        foreach ($orderIds as $orderId) {
            $pdo->prepare('DELETE FROM checkout_requests WHERE order_id = ?')->execute([$orderId]);
            $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$orderId]);
        }
        foreach ($userIds as $userId) {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        }
        if ($adminId > 0) {
            $pdo->prepare('DELETE FROM admins WHERE id = ?')->execute([$adminId]);
        }
        $GLOBALS['lastRaw'] = '[admin customer fixture omitted]';
    }
})();
