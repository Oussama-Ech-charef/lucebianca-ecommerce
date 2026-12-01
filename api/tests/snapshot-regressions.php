<?php

declare(strict_types=1);

/** Purchase-time metadata, payload compatibility, and the additive upgrade. */
if (PHP_SAPI !== 'cli' || !defined('LB_API_TEST_RUNNER')) {
    http_response_code(404);
    exit;
}

(static function () use ($pdo, $dbName, $dbHost, $dbPort, $dbUser, $dbPass, $envFile, $repoRoot): void {
    $GLOBALS['lastRaw'] = '[snapshot response omitted]';
    if (preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', $dbName) !== 1
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
        throw new RuntimeException('Snapshot tests require the isolated API database.');
    }
    require_once $repoRoot . '/api/src/autoload.php';
    App\Core\Env::load((string) $envFile);
    if (App\Core\Env::get('APP_ENV') !== 'testing' || App\Core\Env::get('DB_NAME') !== $dbName
        || App\Core\Env::get('RESEND_API_KEY', '') !== '') {
        throw new RuntimeException('Snapshot tests refuse a non-test environment.');
    }
    $request = static function (string $method, string $path, ?array $body = null, array $headers = []): array {
        $response = httpRequest($method, $path, $body, $headers, true);
        $GLOBALS['lastRaw'] = '[snapshot response omitted]';
        return $response;
    };
    $productIds = [];
    $orderIds = [];
    $adminId = 0;
    $scratchName = $dbName . '_snapshot025';
    $scratchCreated = false;
    $setting = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'notify_customer_shipping_update'");
    $setting->execute();
    $notificationSetting = $setting->fetch(PDO::FETCH_ASSOC);
    $notifications = [];
    $orders = new App\Services\OrderService(null, static function (App\Models\Order $order, string $recipient) use (&$notifications): void {
        $notifications[] = ['items' => $order->toArray()['items'], 'recipient' => $recipient,
            'transaction_open' => App\Core\Database::get()->inTransaction()];
    });
    $newProduct = static function (bool $withImage) use ($pdo, &$productIds): array {
        $marker = bin2hex(random_bytes(8));
        $name = 'Purchased snapshot tee ' . $marker;
        $slug = 'purchased-snapshot-' . $marker;
        $sku = 'SNAP-ORIGINAL-' . $marker;
        $image = $withImage ? 'https://res.cloudinary.com/synthetic/image/upload/original_' . $marker . '.webp' : null;
        $query = $pdo->prepare("INSERT INTO products (name, slug, base_price, is_active) VALUES (?, ?, '25.00', 1)");
        $query->execute([$name, $slug]);
        $productId = (int) $pdo->lastInsertId();
        $productIds[] = $productId;
        $query = $pdo->prepare("INSERT INTO product_variants (product_id, size, color, sku, stock_quantity) VALUES (?, 'S', 'Black', ?, 20)");
        $query->execute([$productId, $sku]);
        $variantId = (int) $pdo->lastInsertId();
        if ($withImage) {
            $query = $pdo->prepare('INSERT INTO product_images (product_id, image_url, is_main, sort_order) VALUES (?, ?, ?, ?)');
            $query->execute([$productId, 'https://res.cloudinary.com/synthetic/image/upload/gallery_' . $marker . '.webp', 0, 1]);
            $query->execute([$productId, $image, 1, 3]);
        }
        return ['product' => $productId, 'variant' => $variantId, 'name' => $name, 'slug' => $slug, 'sku' => $sku, 'image' => $image, 'marker' => $marker];
    };
    $purchase = static function (array $fixture) use ($orders, &$orderIds): App\Models\Order {
        $lines = [['variant_id' => $fixture['variant'], 'quantity' => 1]];
        $quote = $orders->validateCart($lines, null, 'Test city')['quote'];
        $order = $orders->placeOrder('Snapshot buyer', '0699999998', 'snapshot-' . bin2hex(random_bytes(8)) . '@example.test',
            'Synthetic snapshot address', 'Test city', '00000', 'cod', $lines,
            null, null, 'snapshot-' . bin2hex(random_bytes(16)), $quote);
        $orderIds[] = $order->id;
        return $order;
    };
    $snapshotFields = ['snapshot_version', 'product_id_at_purchase', 'product_name_at_purchase', 'product_slug_at_purchase',
        'sku_at_purchase', 'size_at_purchase', 'color_at_purchase', 'image_url_at_purchase'];

    try {
        $pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('notify_customer_shipping_update', '1')
            ON DUPLICATE KEY UPDATE setting_value = '1'");
        $fixture = $newProduct(true);
        $order = $purchase($fixture);
        $originalItems = $order->items;
        $item = $originalItems[0];
        check($item['product_id'] === $fixture['product'] && $item['product_name'] === $fixture['name']
            && $item['product_slug'] === $fixture['slug'] && $item['sku'] === $fixture['sku']
            && $item['size'] === 'S' && $item['color'] === 'Black' && $item['image_url'] === $fixture['image']
            && $item['quantity'] === 1 && $item['price_at_purchase'] === '25.00',
            'new order lines capture product identity, variant attributes, selected main image and price');
        $query = $pdo->prepare('SELECT snapshot_version, product_name_at_purchase, image_url_at_purchase FROM order_items WHERE order_id = ?');
        $query->execute([$order->id]);
        $captured = $query->fetch(PDO::FETCH_ASSOC);
        check((int) $captured['snapshot_version'] === 1 && $captured['product_name_at_purchase'] === $fixture['name']
            && $captured['image_url_at_purchase'] === $fixture['image'], 'purchase snapshots are persisted rather than assembled from live metadata');

        $changedName = 'Renamed after purchase ' . $fixture['marker'];
        $changedSlug = 'renamed-after-purchase-' . $fixture['marker'];
        $changedSku = 'SNAP-CHANGED-' . $fixture['marker'];
        $changedImage = 'https://res.cloudinary.com/synthetic/image/upload/changed_' . $fixture['marker'] . '.webp';
        $pdo->prepare('UPDATE products SET name = ?, slug = ? WHERE id = ?')->execute([$changedName, $changedSlug, $fixture['product']]);
        $pdo->prepare("UPDATE product_variants SET size = 'L', color = 'White', sku = ? WHERE id = ?")->execute([$changedSku, $fixture['variant']]);
        $pdo->prepare('UPDATE product_images SET image_url = ? WHERE product_id = ? AND is_main = 1')->execute([$changedImage, $fixture['product']]);
        check($orders->getOrder($order->id)->items === $originalItems, 'catalog rename, slug, SKU, size, color and image changes leave earlier order lines unchanged');

        [$status, , $public] = $request('GET', '/api/orders/' . $order->id . '?token=' . rawurlencode((string) $order->lookupToken));
        check($status === 200 && ($public['data']['items'] ?? null) === $originalItems, 'authorized customer order detail returns immutable purchase metadata');
        $adminEmail = 'snapshot-admin-' . bin2hex(random_bytes(8)) . '@example.test';
        $adminPassword = 'SyntheticSnapshotAdmin123!';
        $pdo->prepare("INSERT INTO admins (name, email, password_hash, role) VALUES ('Snapshot admin fixture', ?, ?, 'admin')")
            ->execute([$adminEmail, password_hash($adminPassword, PASSWORD_DEFAULT)]);
        $adminId = (int) $pdo->lastInsertId();
        $adminSession = (new App\Services\AdminAuthService())->login($adminEmail, $adminPassword);
        [$status, , $admin] = $request('GET', '/api/admin/orders/' . $order->id, null, ['Authorization' => 'Bearer ' . $adminSession['token']]);
        $expectedKeys = ['id', 'product_variant_id', 'quantity', 'price_at_purchase', 'size', 'color', 'sku', 'product_id', 'product_name', 'product_slug', 'image_url'];
        $actualKeys = array_keys($admin['data']['items'][0] ?? []);
        sort($expectedKeys);
        sort($actualKeys);
        check($status === 200 && ($admin['data']['items'] ?? null) === $originalItems && $actualKeys === $expectedKeys
            && !array_key_exists('lookup_token', $admin['data'] ?? []), 'admin order detail preserves its existing item payload and guest-token privacy');

        $orders->adminUpdate($order->id, ['status' => 'processing']);
        check(count($notifications) === 1 && $notifications[0]['items'] === $originalItems
            && $notifications[0]['recipient'] === $order->email && !$notifications[0]['transaction_open'],
            'post-commit shipping notification receives immutable items in the existing email payload shape');
        $laterOrder = $purchase($fixture);
        check($laterOrder->items[0]['product_name'] === $changedName && $laterOrder->items[0]['product_slug'] === $changedSlug
            && $laterOrder->items[0]['sku'] === $changedSku && $laterOrder->items[0]['size'] === 'L'
            && $laterOrder->items[0]['color'] === 'White' && $laterOrder->items[0]['image_url'] === $changedImage
            && $orders->getOrder($order->id)->items === $originalItems,
            'later purchases capture the updated catalog without rewriting earlier purchases');

        $withoutImage = $newProduct(false);
        $imageLessOrder = $purchase($withoutImage);
        $pdo->prepare('INSERT INTO product_images (product_id, image_url, is_main, sort_order) VALUES (?, ?, 1, 0)')
            ->execute([$withoutImage['product'], 'https://res.cloudinary.com/synthetic/image/upload/added_later.webp']);
        $query = $pdo->prepare('SELECT snapshot_version, image_url_at_purchase FROM order_items WHERE order_id = ?');
        $query->execute([$imageLessOrder->id]);
        $imageLessRow = $query->fetch(PDO::FETCH_ASSOC);
        check((int) $imageLessRow['snapshot_version'] === 1 && $imageLessRow['image_url_at_purchase'] === null
            && $orders->getOrder($imageLessOrder->id)->items[0]['image_url'] === null,
            'a deliberately absent purchase image remains NULL after a later catalog upload');

        $restricted = false;
        try {
            $pdo->prepare('DELETE FROM product_variants WHERE id = ?')->execute([$fixture['variant']]);
        } catch (PDOException $error) {
            $restricted = (string) $error->getCode() === '23000';
        }
        check($restricted && $orders->getOrder($order->id)->items === $originalItems, 'snapshot storage retains the existing restriction on deleting an ordered variant');

        if (strlen($scratchName) > 64) {
            throw new RuntimeException('Snapshot migration scratch name exceeds the engine limit.');
        }
        $pdo->exec("CREATE DATABASE `{$scratchName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $scratchCreated = true;
        $scratch = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$scratchName};charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (['products', 'product_variants', 'product_images', 'orders', 'order_items'] as $table) {
            $scratch->exec("CREATE TABLE `{$table}` LIKE `{$dbName}`.`{$table}`");
        }
        foreach ($snapshotFields as $field) {
            $scratch->exec("ALTER TABLE order_items DROP COLUMN `{$field}`");
        }
        $scratch->exec("INSERT INTO products (name, slug, base_price) VALUES ('Upgrade-known product', 'upgrade-known', '25.00'), ('Upgrade-known imageless', 'upgrade-imageless', '25.00')");
        $scratch->exec("INSERT INTO product_variants (product_id, size, color, sku) VALUES (1, 'M', 'Blue', 'UPGRADE-KNOWN'), (2, 'S', 'Black', 'UPGRADE-IMAGELESS')");
        $scratch->exec("INSERT INTO product_images (product_id, image_url, is_main) VALUES (1, 'https://res.cloudinary.com/synthetic/image/upload/upgrade_known.webp', 1)");
        $scratch->prepare("INSERT INTO orders (total_amount, shipping_address, customer_name, phone, lookup_token, payment_method) VALUES ('50.00', 'Existing address', 'Existing order', '0600000000', ?, 'cod')")
            ->execute([bin2hex(random_bytes(32))]);
        $scratch->exec("INSERT INTO order_items (order_id, product_variant_id, quantity, price_at_purchase) VALUES (1, 1, 1, '20.00'), (1, 2, 1, '30.00')");
        $migration = (string) file_get_contents($repoRoot . '/database/migrations/025_add_order_item_snapshots.sql');
        $apply = static function () use ($scratch, $migration): void {
            foreach (App\Core\MigrationRunner::executableStatements($migration) as $statement) {
                $result = $scratch->query($statement);
                if ($result instanceof PDOStatement) {
                    $result->closeCursor();
                }
            }
        };
        $apply();
        $upgraded = $scratch->query('SELECT * FROM order_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        check(count($upgraded) === 2 && (int) $upgraded[0]['snapshot_version'] === 1
            && $upgraded[0]['product_name_at_purchase'] === 'Upgrade-known product' && $upgraded[0]['sku_at_purchase'] === 'UPGRADE-KNOWN'
            && $upgraded[0]['size_at_purchase'] === 'M' && $upgraded[0]['color_at_purchase'] === 'Blue'
            && $upgraded[0]['price_at_purchase'] === '20.00' && $upgraded[0]['image_url_at_purchase'] !== null
            && (int) $upgraded[1]['snapshot_version'] === 1 && $upgraded[1]['image_url_at_purchase'] === null,
            'migration 025 preserves historical prices and freezes only the currently known legacy catalog metadata');
        $scratch->exec("UPDATE products SET name = 'Changed after upgrade', slug = CONCAT(slug, '-later')");
        $scratch->exec("UPDATE product_variants SET size = 'L', color = 'Red', sku = CONCAT(sku, '-LATER')");
        $scratch->exec("UPDATE product_images SET image_url = 'https://res.cloudinary.com/synthetic/image/upload/upgrade_changed.webp'");
        $scratch->exec("INSERT INTO product_images (product_id, image_url, is_main) VALUES (2, 'https://res.cloudinary.com/synthetic/image/upload/legacy_added_later.webp', 1)");
        $apply();
        check($scratch->query('SELECT * FROM order_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $upgraded,
            'reapplying migration 025 never overwrites captured legacy metadata or fills an intentionally NULL image');
        $scratch = null;
        check(!App\Core\Database::get()->inTransaction(), 'snapshot creation and payload/notification reads leave no open transaction');
    } finally {
        if ($scratchCreated) {
            $pdo->exec("DROP DATABASE IF EXISTS `{$scratchName}`");
        }
        foreach ($orderIds as $orderId) {
            $pdo->prepare('DELETE FROM checkout_requests WHERE order_id = ?')->execute([$orderId]);
            $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$orderId]);
        }
        foreach ($productIds as $productId) {
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
        }
        if ($adminId > 0) {
            $pdo->prepare('DELETE FROM admins WHERE id = ?')->execute([$adminId]);
        }
        if ($notificationSetting === false) {
            $pdo->exec("DELETE FROM settings WHERE setting_key = 'notify_customer_shipping_update'");
        } else {
            $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('notify_customer_shipping_update', ?)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$notificationSetting['setting_value']]);
        }
        $GLOBALS['lastRaw'] = '[snapshot response omitted]';
    }
})();
