<?php

declare(strict_types=1);

/** Integration checks for the bounded CLI job, separate from service tests. */
if (PHP_SAPI !== 'cli' || !defined('LB_API_TEST_RUNNER')) {
    http_response_code(404);
    exit;
}

(static function () use ($pdo, $dbName, $envFile, $repoRoot): void {
    $GLOBALS['lastRaw'] = '[expiry fixture response omitted]';
    if (preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', $dbName) !== 1
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName
        || !is_file((string) $envFile)) {
        throw new RuntimeException('Expiry job tests require the isolated API database.');
    }
    require_once $repoRoot . '/api/src/autoload.php';
    App\Core\Env::load((string) $envFile);
    if (App\Core\Env::get('APP_ENV') !== 'testing' || App\Core\Env::get('DB_NAME') !== $dbName
        || App\Core\Env::get('RESEND_API_KEY', '') !== '') {
        throw new RuntimeException('Expiry job tests refuse a non-test environment.');
    }

    $productId = 0;
    $fixtures = [];
    $emails = [];
    $tokens = [];
    $jobLock = 'lb-expiry:' . substr(hash('sha256', $dbName), 0, 50);
    $lockHeld = false;
    $runJob = static function (array $arguments) use ($repoRoot, $envFile): array {
        if (!is_file((string) $envFile)) {
            throw new RuntimeException('The isolated expiry environment is unavailable.');
        }
        $process = proc_open(
            array_merge([PHP_BINARY, $repoRoot . '/api/scripts/expire-unconfirmed-orders.php'], $arguments),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $repoRoot,
            array_merge(getenv() ?: [], ['LB_TEST_ENV_FILE' => (string) $envFile])
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the isolated expiry job.');
        }
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $output, $errors];
    };
    $seed = static function (string $method, int $ageHours, string $status = 'pending', string $payment = 'pending') use ($pdo, &$productId, &$fixtures, &$emails, &$tokens): int {
        if ($productId === 0) {
            $query = $pdo->prepare("INSERT INTO products (name, slug, base_price, is_active) VALUES ('Expiry job fixture', ?, '25.00', 1)");
            $query->execute(['expiry-job-' . bin2hex(random_bytes(8))]);
            $productId = (int) $pdo->lastInsertId();
        }
        $marker = bin2hex(random_bytes(8));
        $query = $pdo->prepare("INSERT INTO product_variants (product_id, size, color, sku, stock_quantity) VALUES (?, 'M', ?, ?, 9)");
        $query->execute([$productId, 'Expiry-' . $marker, 'EXP-' . $marker]);
        $variantId = (int) $pdo->lastInsertId();
        $email = 'expiry-' . $marker . '@example.test';
        $token = bin2hex(random_bytes(32));
        $emails[] = $email;
        $tokens[] = $token;
        $query = $pdo->prepare("INSERT INTO orders
            (status, total_amount, subtotal_amount, shipping_cost, shipping_address, city, postal_code, customer_name,
             phone, email, lookup_token, payment_method, payment_status, payment_tracking_version, created_at)
            VALUES (?, '25.00', '25.00', '0.00', 'Synthetic expiry address', 'Test city', '00000',
                'Expiry job fixture', '0699999999', ?, ?, ?, ?, 1, DATE_SUB(NOW(), INTERVAL ? HOUR))");
        $query->execute([$status, $email, $token, $method, $payment, $ageHours]);
        $id = (int) $pdo->lastInsertId();
        $fixtures[$id] = $variantId;
        $pdo->prepare("INSERT INTO order_items (order_id, product_variant_id, quantity, price_at_purchase) VALUES (?, ?, 1, '25.00')")->execute([$id, $variantId]);
        return $id;
    };
    $state = static function () use ($pdo, &$fixtures): array {
        $states = [];
        foreach ($fixtures as $id => $variantId) {
            $query = $pdo->prepare('SELECT status, payment_status, inventory_released_at FROM orders WHERE id = ?');
            $query->execute([$id]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            $query = $pdo->prepare('SELECT stock_quantity FROM product_variants WHERE id = ?');
            $query->execute([$variantId]);
            $states[$id] = $row + ['stock' => (int) $query->fetchColumn()];
        }
        return $states;
    };

    try {
        $oldCod = $seed('cod', 49);
        $oldWhatsApp = $seed('whatsapp', 49);
        $fresh = $seed('cod', 47);
        $processing = $seed('whatsapp', 49, 'processing');
        $paid = $seed('cod', 49, 'pending', 'paid');
        $initial = $state();
        // Existing card-only suites cover their own age/remote-provider paths.
        // Keep this CLI fixture focused on the new offline selection branch.
        $baseArguments = ['--minutes=100000', '--hours=48', '--batch-size=1'];

        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$jobLock]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Could not hold the isolated expiry job lock.');
        }
        $lockHeld = true;
        [$lockedCode, $lockedOutput, $lockedErrors] = $runJob(array_merge($baseArguments, ['--max-batches=1']));
        check($lockedCode === 0 && $lockedErrors === '' && str_contains($lockedOutput, 'already running') && $state() === $initial,
            'a concurrent expiry job exits normally under the database-scoped job lock without changing reservations');
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$jobLock]);
        $lockHeld = false;

        [$firstCode, $firstOutput, $firstErrors] = $runJob(array_merge($baseArguments, ['--max-batches=1']));
        check($firstCode === 0 && $firstErrors === '' && str_contains($firstOutput, 'Expired 1/1 orders')
            && str_contains($firstOutput, 'Candidate batch limit reached'),
            'a one-batch expiry run reports its bounded progress and deferred work');
        $afterFirst = $state();
        check($afterFirst[$oldCod]['status'] === 'cancelled' && $afterFirst[$oldCod]['stock'] === 10
            && $afterFirst[$oldWhatsApp] === $initial[$oldWhatsApp],
            'the bounded job releases only its first eligible order and leaves the next reservation pending');

        [$secondCode, $secondOutput, $secondErrors] = $runJob(array_merge($baseArguments, ['--max-batches=5']));
        check($secondCode === 0 && $secondErrors === '' && str_contains($secondOutput, 'Expired 1/1 orders'),
            'a later expiry invocation resumes the remaining eligible work');
        $afterSecond = $state();
        check($afterSecond[$oldCod] === $afterFirst[$oldCod]
            && $afterSecond[$oldWhatsApp]['status'] === 'cancelled' && $afterSecond[$oldWhatsApp]['stock'] === 10
            && $afterSecond[$oldWhatsApp]['payment_status'] === 'pending'
            && $afterSecond[$oldWhatsApp]['inventory_released_at'] !== null,
            'the CLI releases overdue WhatsApp stock once while preserving payment truth and the earlier completed release');
        check($afterSecond[$fresh] === $initial[$fresh] && $afterSecond[$processing] === $initial[$processing] && $afterSecond[$paid] === $initial[$paid],
            'the generic expiry selection excludes fresh, processing and paid offline orders');

        [$repeatCode, $repeatOutput, $repeatErrors] = $runJob(array_merge($baseArguments, ['--max-batches=5']));
        check($repeatCode === 0 && $repeatErrors === '' && str_contains($repeatOutput, 'No stale unconfirmed orders') && $state() === $afterSecond,
            'repeating a drained expiry job changes no stock or terminal order state');
        [$invalidCode, $invalidOutput, $invalidErrors] = $runJob(['--batch-size=0']);
        check($invalidCode === 2 && $state() === $afterSecond && str_contains($invalidErrors, 'invalid configuration'),
            'invalid expiry options fail before any reservation changes');

        $output = $lockedOutput . $lockedErrors . $firstOutput . $firstErrors . $secondOutput . $secondErrors
            . $repeatOutput . $repeatErrors . $invalidOutput . $invalidErrors;
        $safe = !str_contains($output, '0699999999') && !str_contains($output, 'Synthetic expiry address');
        foreach (array_merge($emails, $tokens) as $privateValue) {
            $safe = $safe && !str_contains($output, $privateValue);
        }
        check($safe, 'expiry CLI output excludes synthetic customer contact, address and lookup credentials');
    } finally {
        if ($lockHeld) {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$jobLock]);
        }
        foreach ($fixtures as $id => $variantId) {
            $pdo->prepare('DELETE FROM checkout_requests WHERE order_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM orders WHERE id = ?')->execute([$id]);
        }
        if ($productId > 0) {
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
        }
        $GLOBALS['lastRaw'] = '[expiry fixture response omitted]';
    }
})();
