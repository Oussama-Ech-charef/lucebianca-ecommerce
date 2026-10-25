<?php

/** Synthetic catalog/admin regression fixtures; included by the API runner. */
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/autoload.php';

// Worker payloads and results never contain real credentials or response tokens.
if (($argv[1] ?? null) === '--catalog-admin-worker') {
    try {
        $input = json_decode((string) fgets(STDIN), true, 64, JSON_THROW_ON_ERROR);
        App\Core\Env::load((string) ($input['environment'] ?? ''));
        if (App\Core\Env::get('APP_ENV') !== 'testing'
            || App\Core\Env::get('DB_NAME') !== ($input['database'] ?? null)
            || preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', (string) App\Core\Env::get('DB_NAME')) !== 1) {
            throw new RuntimeException('Invalid worker environment.');
        }
        $connection = App\Core\Database::get();
        echo json_encode(['ready' => true, 'connection' => (int) $connection->query('SELECT CONNECTION_ID()')->fetchColumn()]) . "\n";
        fflush(STDOUT);
        if (trim((string) fgets(STDIN)) !== 'go') {
            throw new RuntimeException('Invalid worker barrier.');
        }
        try {
            if (($input['operation'] ?? '') === 'product') {
                (new App\Repositories\ProductRepository())->update((int) $input['id'], $input['fields']);
            } elseif (($input['operation'] ?? '') === 'login') {
                (new App\Services\AdminAuthService())->login($input['email'], $input['password']);
            } else {
                throw new RuntimeException('Unknown worker operation.');
            }
            $outcome = 'accepted';
        } catch (App\Core\ValidationException) {
            $outcome = 'validation';
        } catch (App\Core\InvalidCredentialsException) {
            $outcome = 'rejected';
        }
        echo json_encode(['outcome' => $outcome]) . "\n";
        exit(0);
    } catch (Throwable) {
        echo json_encode(['outcome' => 'error']) . "\n";
        exit(1);
    }
}

(function () use ($pdo, $envFile, $dbName): void {
    if (App\Core\Env::get('APP_ENV') !== 'testing'
        || App\Core\Env::get('DB_NAME') !== $dbName
        || preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', $dbName) !== 1) {
        throw new RuntimeException('Catalog/admin regressions require the isolated API environment.');
    }
    $request = static function (string $method, string $path, ?array $body = null, array $headers = []): array {
        $response = httpRequest($method, $path, $body, $headers, true);
        $GLOBALS['lastRaw'] = '[catalog/admin response omitted]';
        return $response;
    };
    $marker = bin2hex(random_bytes(6));
    $password = 'Synthetic-admin-password-123';
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $admins = new App\Repositories\AdminRepository();
    $adminService = new App\Services\AdminAuthService();
    $adminA = $admins->create('Catalog operator A', 'catalog-a-' . $marker . '@example.test', $hash);
    $adminB = $admins->create('Catalog operator B', 'catalog-b-' . $marker . '@example.test', $hash);
    $sessionA1 = $adminService->login('catalog-a-' . $marker . '@example.test', $password);
    $sessionA2 = $adminService->login('catalog-a-' . $marker . '@example.test', $password);
    $sessionB = $adminService->login('catalog-b-' . $marker . '@example.test', $password);
    [, , $csrf] = $request('GET', '/api/csrf-token');
    $csrfHeaders = ['X-CSRF-Token' => $csrf['csrf_token'] ?? ''];
    $authA1 = ['Authorization' => 'Bearer ' . $sessionA1['token']];
    $authA2 = ['Authorization' => 'Bearer ' . $sessionA2['token']];
    $authB = ['Authorization' => 'Bearer ' . $sessionB['token']];

    [$status] = $request('POST', '/api/admin/auth/logout', [], $authA2);
    check($status === 403, 'Admin logout requires CSRF and does not revoke an unconfirmed request');
    [$status] = $request('GET', '/api/admin/auth/me', null, $authA2);
    check($status === 200, 'Admin session remains valid after a rejected logout request');
    [$status, $headers] = $request('POST', '/api/admin/auth/logout', [], $authA1 + $csrfHeaders);
    check($status === 204 && str_contains($headers['set-cookie'] ?? '', 'lb_admin_refresh=')
        && str_contains($headers['set-cookie'] ?? '', 'Max-Age=0'), 'Admin logout revokes its server session and clears the refresh cookie');
    [$status] = $request('GET', '/api/admin/auth/me', null, $authA1);
    check($status === 401, 'A copied admin access JWT stops working immediately after logout');
    [$status] = $request('GET', '/api/admin/auth/me', null, $authA2);
    check($status === 200, 'Logging out one browser preserves another session for the same admin');
    [$status] = $request('GET', '/api/admin/auth/me', null, $authB);
    check($status === 200, 'Logging out one admin preserves an independent admin account');
    $claimsA2 = App\Core\Auth::verify($sessionA2['token']);
    [$status] = $request('POST', '/api/admin/auth/logout', ['admin_id' => $adminA, 'session_id' => $claimsA2['sid']], $authB + $csrfHeaders);
    check($status === 204, 'Admin logout derives the session from verified claims rather than request identifiers');
    [$status] = $request('GET', '/api/admin/auth/me', null, $authB);
    check($status === 401, 'Spoofed logout body still revokes only the presenting admin');
    [$status] = $request('GET', '/api/admin/auth/me', null, $authA2);
    check($status === 200, 'Spoofed logout body cannot revoke another admin session');
    [$status] = $request('POST', '/api/admin/auth/logout', [], $csrfHeaders);
    check($status === 401, 'Unauthenticated callers cannot revoke admin sessions');
    $customerId = (new App\Repositories\UserRepository())->create('Catalog customer', 'catalog-customer-' . $marker . '@example.test', $hash, null, null, true);
    $customerJwt = App\Core\Auth::issue($customerId, 'user', 3600, null, 0);
    [$status] = $request('POST', '/api/admin/auth/logout', [], ['Authorization' => 'Bearer ' . $customerJwt] + $csrfHeaders);
    check($status === 403, 'Customer JWTs cannot use the admin logout endpoint');

    $baseProduct = ['name' => 'Catalog regression', 'slug' => 'catalog-' . $marker,
        'base_price' => '100.00', 'sale_price' => '50.00', 'meta_title' => 'Catalog fixture',
        'meta_description' => 'Synthetic catalog regression metadata',
        'variants' => [['size' => 'M', 'color' => 'Black', 'sku' => 'CAT-' . $marker, 'stock_quantity' => 10]]];
    [$status, , $created] = $request('POST', '/api/admin/products', $baseProduct, $authA2 + $csrfHeaders);
    check($status === 201, 'Catalog fixture product and variant are created atomically');
    $productId = (int) ($created['data']['id'] ?? 0);
    $variantId = (int) ($created['data']['variants'][0]['id'] ?? 0);
    if ($productId < 1 || $variantId < 1) {
        throw new RuntimeException('Catalog fixture creation failed.');
    }
    [$status] = $request('PUT', '/api/admin/products/' . $productId, ['base_price' => '40.00'], $authA2 + $csrfHeaders);
    check($status === 422, 'Base-only price edit cannot invalidate the retained sale price');
    $priceState = $pdo->query('SELECT base_price, sale_price FROM products WHERE id = ' . $productId)->fetch(PDO::FETCH_ASSOC);
    check($priceState['base_price'] === '100.00' && $priceState['sale_price'] === '50.00', 'Rejected merged-price update leaves both persisted prices unchanged');
    [$status, , $cleared] = $request('PUT', '/api/admin/products/' . $productId, ['base_price' => '40.00', 'sale_price' => null], $authA2 + $csrfHeaders);
    check($status === 200 && $cleared['data']['sale_price'] === null, 'Clearing the sale and lowering the base price together is supported');
    [$status] = $request('PUT', '/api/admin/products/' . $productId, ['base_price' => '100.00', 'sale_price' => '50.00'], $authA2 + $csrfHeaders);
    check($status === 200, 'Valid merged price pair is accepted');

    foreach (['name' => str_repeat('n', 151), 'slug' => str_repeat('s', 181),
        'meta_title' => str_repeat('t', 161), 'meta_description' => str_repeat('d', 321),
        'description' => str_repeat('x', 65536), 'base_price' => ['invalid'],
        'sale_price' => true, 'is_active' => ['invalid'], 'category_id' => '4294967296'] as $field => $value) {
        [$status, , $body] = $request('POST', '/api/admin/products', array_replace($baseProduct, [$field => $value]), $authA2 + $csrfHeaders);
        check($status === 422 && isset($body['errors'][$field]), 'Catalog create rejects invalid database boundary for ' . $field);
        [$status, , $body] = $request('PUT', '/api/admin/products/' . $productId, [$field => $value], $authA2 + $csrfHeaders);
        check($status === 422 && isset($body['errors'][$field]), 'Catalog update rejects invalid database boundary for ' . $field);
    }
    [$status] = $request('PUT', '/api/admin/products/' . $productId, ['name' => str_repeat('é', 150),
        'meta_title' => str_repeat('t', 160), 'meta_description' => str_repeat('d', 320),
        'description' => str_repeat('x', 65535)], $authA2 + $csrfHeaders);
    check($status === 200, 'Catalog text boundaries count Unicode characters and TEXT bytes correctly');
    [$status] = $request('PUT', '/api/admin/products/' . $productId, ['slug' => str_repeat('ß', 100)], $authA2 + $csrfHeaders);
    check($status === 422, 'Normalized slug expansion cannot overflow its database column');
    [$status] = $request('PUT', '/api/admin/products/' . $productId, ['name' => 'Catalog regression'], $authA2 + $csrfHeaders);
    check($status === 200, 'Catalog metadata remains editable after boundary validation');

    $newVariant = ['size' => 'L', 'color' => 'Blue', 'sku' => 'CAT-NEW-' . $marker, 'stock_quantity' => 1];
    foreach (['size' => str_repeat('s', 11), 'color' => str_repeat('c', 51), 'sku' => str_repeat('k', 61),
        'stock_quantity' => '4294967296', 'price' => ['invalid']] as $field => $value) {
        [$status, , $body] = $request('POST', '/api/admin/products/' . $productId . '/variants', array_replace($newVariant, [$field => $value]), $authA2 + $csrfHeaders);
        check($status === 422 && isset($body['errors'][$field]), 'Variant create rejects invalid database boundary for ' . $field);
        $payload = [$field => $value];
        if ($field === 'stock_quantity') {
            $payload['expected_stock_quantity'] = 10;
        }
        [$status, , $body] = $request('PUT', '/api/admin/variants/' . $variantId, $payload, $authA2 + $csrfHeaders);
        check($status === 422 && isset($body['errors'][$field]), 'Variant update rejects invalid database boundary for ' . $field);
    }
    [$status, , $body] = $request('POST', '/api/admin/products', array_replace($baseProduct, [
        'slug' => 'invalid-nested-' . $marker,
        'variants' => [array_replace($newVariant, ['size' => str_repeat('s', 11)])],
    ]), $authA2 + $csrfHeaders);
    check($status === 422 && isset($body['errors']['variants.0.size']), 'Nested product variants enforce the same size limit');
    [$status, , $boundaryVariant] = $request('POST', '/api/admin/products/' . $productId . '/variants', [
        'size' => 'SIZE123456', 'color' => str_repeat('c', 50),
        'sku' => substr('CAT-BOUND-' . $marker . str_repeat('s', 60), 0, 60),
        'price' => '99999999.99', 'stock_quantity' => '4294967295',
    ], $authA2 + $csrfHeaders);
    check($status === 201 && ($boundaryVariant['data']['stock_quantity'] ?? null) === 4294967295,
        'Variant schema boundaries accept ten-character size, maximum text, price and unsigned stock');
    $sizeName = 'S' . substr($marker, 0, 9);
    [$status] = $request('POST', '/api/admin/sizes', ['name' => str_repeat('z', 11)], $authA2 + $csrfHeaders);
    check($status === 422, 'Size catalog cannot advertise labels longer than product_variants accepts');
    [$status] = $request('POST', '/api/admin/sizes', ['name' => $sizeName], $authA2 + $csrfHeaders);
    check($status === 201, 'Size catalog accepts its ten-character boundary');

    [$status, , $cart] = $request('POST', '/api/cart', ['items' => [['variant_id' => $variantId, 'quantity' => 1]]], $csrfHeaders);
    check($status === 200 && isset($cart['data']['quote']), 'Checkout stock regression obtains an authoritative quote');
    [$status] = $request('POST', '/api/orders', [
        'customer_name' => 'Catalog checkout fixture', 'phone' => '0600000011',
        'email' => 'catalog-checkout-' . $marker . '@example.test', 'shipping_address' => 'Synthetic address',
        'city' => 'Test city', 'postal_code' => '00000', 'payment_method' => 'cod',
        'items' => [['variant_id' => $variantId, 'quantity' => 1]], 'expected_quote' => $cart['data']['quote'],
    ], $csrfHeaders + ['Idempotency-Key' => 'catalog-' . bin2hex(random_bytes(16))]);
    check($status === 201, 'Customer checkout reserves stock while the administrator has a loaded snapshot');
    [$status, , $updated] = $request('PUT', '/api/admin/variants/' . $variantId, ['color' => 'After checkout'], $authA2 + $csrfHeaders);
    check($status === 200 && $updated['data']['stock_quantity'] === 9, 'Metadata-only variant update preserves concurrent checkout reservations');
    [$status, , $body] = $request('PUT', '/api/admin/variants/' . $variantId, ['stock_quantity' => 10], $authA2 + $csrfHeaders);
    check($status === 422 && isset($body['errors']['expected_stock_quantity']), 'Absolute stock edits require the loaded stock expectation');
    [$status, , $body] = $request('PUT', '/api/admin/variants/' . $variantId,
        ['stock_quantity' => 12, 'expected_stock_quantity' => 10, 'color' => 'Must not persist'], $authA2 + $csrfHeaders);
    check($status === 409 && ($body['code'] ?? '') === 'stock_changed' && ($body['current_stock_quantity'] ?? null) === 9,
        'Stale stock edit returns a reviewable conflict with current stock');
    [$status, , $detail] = $request('GET', '/api/admin/products/' . $productId, null, $authA2);
    check($status === 200 && $detail['data']['variants'][0]['color'] === 'After checkout'
        && $detail['data']['variants'][0]['stock_quantity'] === 9, 'Stale stock edit cannot partially save metadata or resurrect inventory');
    [$status, , $updated] = $request('PUT', '/api/admin/variants/' . $variantId,
        ['stock_quantity' => 9, 'expected_stock_quantity' => 9], $authA2 + $csrfHeaders);
    check($status === 200 && $updated['data']['stock_quantity'] === 9, 'Identical stock compare-and-set is a successful no-op');
    [$status, , $updated] = $request('PUT', '/api/admin/variants/' . $variantId,
        ['stock_quantity' => 12, 'expected_stock_quantity' => 9], $authA2 + $csrfHeaders);
    check($status === 200 && $updated['data']['stock_quantity'] === 12, 'Reviewed stock edit succeeds against the current quantity');

    $start = static function (array $operation) use ($envFile, $dbName): array {
        $process = proc_open([PHP_BINARY, __FILE__, '--catalog-admin-worker'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start catalog/admin worker.');
        }
        fwrite($pipes[0], json_encode($operation + ['environment' => $envFile, 'database' => $dbName], JSON_THROW_ON_ERROR) . "\n");
        fflush($pipes[0]);
        $ready = json_decode((string) fgets($pipes[1]), true);
        if (($ready['ready'] ?? false) !== true) {
            throw new RuntimeException('Catalog/admin worker did not reach its barrier.');
        }
        return ['process' => $process, 'pipes' => $pipes, 'connection' => (int) $ready['connection']];
    };
    $awaitLocks = static function (array $workers) use ($pdo): bool {
        $deadline = microtime(true) + 5;
        $blocked = [];
        do {
            foreach ($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $thread) {
                if (in_array((int) $thread['Id'], array_column($workers, 'connection'), true)
                    && preg_match('/\bFOR\s+UPDATE\b/i', (string) ($thread['Info'] ?? '')) === 1) {
                    $blocked[(int) $thread['Id']] = true;
                }
            }
            if (count($blocked) === count($workers)) {
                return true;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        return false;
    };
    $finish = static function (array $worker): array {
        fclose($worker['pipes'][0]);
        $output = stream_get_contents($worker['pipes'][1]);
        $errors = stream_get_contents($worker['pipes'][2]);
        fclose($worker['pipes'][1]);
        fclose($worker['pipes'][2]);
        $exit = proc_close($worker['process']);
        return ['exit' => $exit, 'errors' => $errors, 'result' => json_decode(trim($output), true)];
    };
    $workers = [];
    try {
        $pdo->beginTransaction();
        $lock = $pdo->prepare('SELECT id FROM products WHERE id = ? FOR UPDATE');
        $lock->execute([$productId]);
        $lock->fetchColumn();
        $workers[] = $start(['operation' => 'product', 'id' => $productId, 'fields' => ['base_price' => '60.00']]);
        $workers[] = $start(['operation' => 'product', 'id' => $productId, 'fields' => ['sale_price' => '80.00']]);
        foreach ($workers as $worker) {
            fwrite($worker['pipes'][0], "go\n");
            fflush($worker['pipes'][0]);
        }
        check($awaitLocks($workers), 'Concurrent price updates both reach the product lock');
        $pdo->commit();
        $results = array_map($finish, $workers);
        $workers = [];
        $outcomes = array_map(static fn (array $result): string => $result['result']['outcome'] ?? 'error', $results);
        sort($outcomes);
        check($outcomes === ['accepted', 'validation'], 'Concurrent partial price updates cannot jointly create an invalid sale/base pair');
        $row = $pdo->query('SELECT base_price, sale_price FROM products WHERE id = ' . $productId)->fetch(PDO::FETCH_ASSOC);
        check((float) $row['sale_price'] > 0 && (float) $row['sale_price'] < (float) $row['base_price'], 'Concurrent price updates preserve the persisted sale-price invariant');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($workers as $worker) {
            @fclose($worker['pipes'][0]);
            @fclose($worker['pipes'][1]);
            @fclose($worker['pipes'][2]);
            proc_terminate($worker['process']);
            proc_close($worker['process']);
        }
    }

    $raceEmail = 'catalog-login-race-' . $marker . '@example.test';
    $raceAdmin = $admins->create('Password race fixture', $raceEmail, $hash);
    $replacementEmail = 'catalog-login-replaced-' . $marker . '@example.test';
    $newPassword = 'Replacement-admin-password-456';
    $workers = [];
    try {
        $pdo->beginTransaction();
        $update = $pdo->prepare('UPDATE admins SET password_hash = ?, email = ? WHERE id = ?');
        $update->execute([password_hash($newPassword, PASSWORD_DEFAULT), $replacementEmail, $raceAdmin]);
        $workers[] = $start(['operation' => 'login', 'email' => $raceEmail, 'password' => $password]);
        fwrite($workers[0]['pipes'][0], "go\n");
        fflush($workers[0]['pipes'][0]);
        check($awaitLocks($workers), 'Old admin credentials wait for the primary-key lock during a password and email change');
        $pdo->commit();
        $result = $finish($workers[0]);
        $workers = [];
        check($result['exit'] === 0 && ($result['result']['outcome'] ?? '') === 'rejected',
            'Old admin credentials cannot mint a session after a concurrent password and email change');
        $count = $pdo->prepare('SELECT COUNT(*) FROM admin_refresh_tokens WHERE admin_id = ? AND revoked_at IS NULL');
        $count->execute([$raceAdmin]);
        check((int) $count->fetchColumn() === 0, 'Rejected old-password race leaves no active admin session');
        $newSession = $adminService->login($replacementEmail, $newPassword);
        check((int) $newSession['admin']['id'] === $raceAdmin, 'Admin can sign in normally with the replacement password');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($workers as $worker) {
            @fclose($worker['pipes'][0]);
            @fclose($worker['pipes'][1]);
            @fclose($worker['pipes'][2]);
            proc_terminate($worker['process']);
            proc_close($worker['process']);
        }
    }
})();

