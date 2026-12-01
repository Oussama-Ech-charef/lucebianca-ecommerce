<?php

declare(strict_types=1);

/**
 * Included by run-api-tests.php after auth-regressions.php. Direct CLI
 * execution is the subprocess worker; credentials and raw tokens travel
 * through stdin and never appear in process arguments or test output.
 */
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
            throw new RuntimeException('Isolated test configuration required.');
        }
        require __DIR__ . '/../src/autoload.php';
        App\Core\Env::load($input['environment']);
        if (App\Core\Env::get('DB_NAME') !== $input['database']
            || App\Core\Env::get('APP_ENV') !== 'testing'
        ) {
            throw new RuntimeException('Isolated test environment required.');
        }
        date_default_timezone_set((string) App\Core\Env::get('APP_TIMEZONE', 'Africa/Casablanca'));
        $connection = App\Core\Database::get();
        if ($connection->query('SELECT DATABASE()')->fetchColumn() !== $input['database']) {
            throw new RuntimeException('Unexpected test database.');
        }
        $connection->exec('SET SESSION innodb_lock_wait_timeout = 10');
        $service = new App\Services\AuthService();
        echo json_encode(['ready' => true, 'connection_id' => (int) $connection->query('SELECT CONNECTION_ID()')->fetchColumn()]) . "\n";
        fflush(STDOUT);
        if (trim((string) fgets(STDIN)) !== 'go') {
            throw new RuntimeException('Worker barrier missing.');
        }
        $diagnostic = [];
        try {
            if (($input['operation'] ?? '') === 'refresh') {
                $service->refresh((string) $input['token']);
            } elseif (($input['operation'] ?? '') === 'reset') {
                $service->resetPassword((string) $input['token'], (string) $input['password']);
            } elseif (($input['operation'] ?? '') === 'request_reset') {
                $service->requestPasswordReset((string) $input['email']);
            } else {
                throw new RuntimeException('Unsupported test operation.');
            }
            $outcome = 'accepted';
        } catch (App\Core\InvalidCredentialsException) {
            $outcome = 'rejected';
        } catch (Throwable $error) {
            $outcome = 'error';
            // Codes identify deadlocks/timeouts without exposing SQL values,
            // reset proofs, credentials, or exception messages.
            $diagnostic['error_type'] = $error::class;
            if ($error instanceof PDOException) {
                $state = (string) ($error->errorInfo[0] ?? $error->getCode());
                $diagnostic['sqlstate'] = preg_match('/^[A-Z0-9]{5}$/D', $state) === 1 ? $state : 'unknown';
                $diagnostic['driver_code'] = (int) ($error->errorInfo[1] ?? 0);
            }
        }
        echo json_encode(['outcome' => $outcome, 'transaction_open' => $connection->inTransaction()] + $diagnostic) . "\n";
        exit(0);
    } catch (Throwable) {
        // Static output only: no passwords, tokens, environment values or SQL.
        fwrite(STDERR, "Auth concurrency worker failed.\n");
        exit(1);
    }
}

(static function () use ($pdo, $dbName, $dbHost, $dbPort, $dbUser, $dbPass, $envFile, $repoRoot): void {
    $GLOBALS['lastRaw'] = '[auth concurrency response omitted]';
    // Guard every fixture mutation, including derived scratch DB names.
    if (preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', $dbName) !== 1
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName
        || !is_file((string) $envFile)
    ) {
        throw new RuntimeException('Auth concurrency tests require the isolated harness database.');
    }
    require_once $repoRoot . '/api/src/autoload.php';
    App\Core\Env::load((string) $envFile);
    if (App\Core\Env::get('DB_NAME') !== $dbName || App\Core\Env::get('APP_ENV') !== 'testing') {
        throw new RuntimeException('Auth concurrency tests refuse a non-test service environment.');
    }

    $fixtureIds = [];
    $newUser = static function (string $purpose) use ($pdo, &$fixtureIds): int {
        $statement = $pdo->prepare('INSERT INTO users (name, email, password_hash, email_verified) VALUES (?, ?, ?, 1)');
        $statement->execute([
            'Auth concurrency fixture',
            'auth-' . $purpose . '-' . bin2hex(random_bytes(8)) . '@example.test',
            password_hash('OriginalAuthFixture123!', PASSWORD_DEFAULT),
        ]);
        $id = (int) $pdo->lastInsertId();
        $fixtureIds[] = $id;
        return $id;
    };
    $seedRefresh = static function (int $userId) use ($pdo): string {
        $raw = bin2hex(random_bytes(32));
        $statement = $pdo->prepare('INSERT INTO refresh_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))');
        $statement->execute([$userId, hash('sha256', $raw)]);
        return $raw;
    };

    /** @return array{process: resource, pipes: array, connection: int} */
    $startWorker = static function (array $operation) use ($dbName, $envFile): array {
        $process = proc_open(
            [PHP_BINARY, __FILE__],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2)
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start auth concurrency worker.');
        }
        fwrite($pipes[0], json_encode($operation + ['database' => $dbName, 'environment' => (string) $envFile], JSON_THROW_ON_ERROR) . "\n");
        fflush($pipes[0]);
        $ready = json_decode((string) fgets($pipes[1]), true);
        if (!is_array($ready) || ($ready['ready'] ?? false) !== true || (int) ($ready['connection_id'] ?? 0) < 1) {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
            throw new RuntimeException('Auth worker did not reach its start barrier.');
        }
        return ['process' => $process, 'pipes' => $pipes, 'connection' => (int) $ready['connection_id']];
    };

    /**
     * Both workers must reach a lock held by the parent before it is released.
     * SHOW FULL PROCESSLIST exposes our own account's connections without
     * requiring PROCESS privileges; inspected SQL is never printed.
     *
     * @return list<array{outcome: string, transaction_open: bool}>
     */
    $race = static function (int $userId, array $operations, string $label) use ($pdo, $startWorker): array {
        $workers = [];
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
            $lock->execute([$userId]);
            $lock->fetchAll();
            $lock = $pdo->prepare('SELECT id FROM refresh_tokens WHERE user_id = ? FOR UPDATE');
            $lock->execute([$userId]);
            $lock->fetchAll();
            foreach ($operations as $operation) {
                $workers[] = $startWorker($operation);
            }
            foreach ($workers as $worker) {
                fwrite($worker['pipes'][0], "go\n");
                fflush($worker['pipes'][0]);
            }
            $blocked = [];
            $deadline = microtime(true) + 5;
            do {
                foreach ($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $thread) {
                    $id = (int) $thread['Id'];
                    $sql = (string) ($thread['Info'] ?? '');
                    if (in_array($id, array_column($workers, 'connection'), true)
                        && (preg_match('/\bFOR\s+UPDATE\b/i', $sql) === 1
                            || preg_match('/^\s*UPDATE\s+`?(?:users|refresh_tokens)`?\b/i', $sql) === 1)
                    ) {
                        $blocked[$id] = true;
                    }
                }
                if (count($blocked) === count($workers)) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            check(count($blocked) === 2, $label . ': both requests reach the protected write concurrently');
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
                $diagnostic = '';
                if (is_array($result) && ($result['outcome'] ?? '') === 'error') {
                    $diagnostic = ' (' . (string) ($result['error_type'] ?? 'unknown')
                        . '; SQLSTATE ' . (string) ($result['sqlstate'] ?? 'n/a')
                        . '; driver ' . (int) ($result['driver_code'] ?? 0) . ')';
                }
                check($code === 0 && $error === '' && is_array($result)
                    && in_array($result['outcome'] ?? '', ['accepted', 'rejected'], true),
                    $label . ': worker exits without infrastructure errors' . $diagnostic);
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

    $triggerName = 'lb_auth_fail_' . bin2hex(random_bytes(6));
    $triggerCreated = false;
    $scratchName = $dbName . '_auth022';
    $scratchCreated = false;
    try {
        $userId = $newUser('refresh');
        $raw = $seedRefresh($userId);
        $results = $race($userId, [
            ['operation' => 'refresh', 'token' => $raw],
            ['operation' => 'refresh', 'token' => $raw],
        ], 'Concurrent refresh');
        $outcomes = array_column($results, 'outcome');
        sort($outcomes);
        check($outcomes === ['accepted', 'rejected'], 'concurrent refresh consumes the original token exactly once');
        check(!in_array(true, array_column($results, 'transaction_open'), true), 'concurrent refresh closes both transactions');
        $statement = $pdo->prepare('SELECT COUNT(*) FROM refresh_tokens WHERE user_id = ? AND revoked_at IS NULL');
        $statement->execute([$userId]);
        check((int) $statement->fetchColumn() === 1, 'concurrent refresh persists exactly one active successor');

        $resetUserId = $newUser('reset');
        $seedRefresh($resetUserId);
        $resetToken = bin2hex(random_bytes(32));
        // Reset expiry is an application-timezone DATETIME, matching
        // requestPasswordReset(); the database session may use UTC.
        $resetExpiry = (new DateTimeImmutable('now', new DateTimeZone((string) App\Core\Env::get('APP_TIMEZONE', 'Africa/Casablanca'))))
            ->modify('+1 hour')->format('Y-m-d H:i:s');
        $statement = $pdo->prepare('UPDATE users SET password_reset_hash = ?, password_reset_expires_at = ? WHERE id = ?');
        $statement->execute([hash('sha256', $resetToken), $resetExpiry, $resetUserId]);
        $passwords = ['ConcurrentResetFirst123!', 'ConcurrentResetSecond123!'];
        $results = $race($resetUserId, [
            ['operation' => 'reset', 'token' => $resetToken, 'password' => $passwords[0]],
            ['operation' => 'reset', 'token' => $resetToken, 'password' => $passwords[1]],
        ], 'Concurrent reset');
        $outcomes = array_column($results, 'outcome');
        sort($outcomes);
        check($outcomes === ['accepted', 'rejected'], 'concurrent password reset consumes the one-time token exactly once');
        check(!in_array(true, array_column($results, 'transaction_open'), true), 'concurrent password reset closes both transactions');
        $statement = $pdo->prepare('SELECT password_hash, password_reset_hash, credential_version FROM users WHERE id = ?');
        $statement->execute([$resetUserId]);
        $resetUser = $statement->fetch(PDO::FETCH_ASSOC);
        $winner = array_search('accepted', array_column($results, 'outcome'), true);
        check(is_int($winner) && password_verify($passwords[$winner], $resetUser['password_hash']), 'concurrent reset stores only the winning password');
        check($resetUser['password_reset_hash'] === null && (int) $resetUser['credential_version'] === 1, 'concurrent reset clears the token and increments credential version once');
        $statement = $pdo->prepare('SELECT COUNT(*) FROM refresh_tokens WHERE user_id = ? AND revoked_at IS NULL');
        $statement->execute([$resetUserId]);
        check((int) $statement->fetchColumn() === 0, 'concurrent reset revokes all prior refresh sessions');

        // Two simultaneous "forgot password" requests must not replace each
        // other's link or enqueue two messages. The user-row lock serializes
        // them; the second sees the cooldown written by the first.
        $requestUserId = $newUser('reset-request');
        $statement = $pdo->prepare('SELECT email FROM users WHERE id = ?');
        $statement->execute([$requestUserId]);
        $requestEmail = (string) $statement->fetchColumn();
        $results = $race($requestUserId, [
            ['operation' => 'request_reset', 'email' => $requestEmail],
            ['operation' => 'request_reset', 'email' => $requestEmail],
        ], 'Concurrent password-reset request');
        check(array_column($results, 'outcome') === ['accepted', 'accepted'],
            'concurrent reset request keeps the public response generic');
        check(!in_array(true, array_column($results, 'transaction_open'), true),
            'concurrent reset request closes both transactions');
        $statement = $pdo->prepare('SELECT COUNT(*) FROM notification_outbox WHERE aggregate_type = ? AND aggregate_id = ?');
        $statement->execute(['user', $requestUserId]);
        check((int) $statement->fetchColumn() === 1,
            'concurrent reset request enqueues exactly one delivery intent');
        $statement = $pdo->prepare('SELECT password_reset_hash, password_reset_issued_at FROM users WHERE id = ?');
        $statement->execute([$requestUserId]);
        $requestUser = $statement->fetch(PDO::FETCH_ASSOC);
        check(is_array($requestUser) && $requestUser['password_reset_hash'] !== null
            && $requestUser['password_reset_issued_at'] !== null,
            'concurrent reset request issues one usable link with its cooldown anchor');

        $rollbackUser = $newUser('rollback');
        $rollbackToken = $seedRefresh($rollbackUser);
        $pdo->exec("CREATE TRIGGER `{$triggerName}` BEFORE INSERT ON refresh_tokens FOR EACH ROW BEGIN IF NEW.user_id = {$rollbackUser} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Auth fixture rejects successor'; END IF; END");
        $triggerCreated = true;
        $service = new App\Services\AuthService();
        $failed = false;
        try {
            $service->refresh($rollbackToken);
        } catch (Throwable) {
            $failed = true;
        }
        check($failed, 'refresh reports failure when successor persistence fails');
        $servicePdo = App\Core\Database::get();
        check(!$servicePdo->inTransaction(), 'failed refresh rolls back and closes its transaction');
        $statement = $pdo->prepare('SELECT revoked_at FROM refresh_tokens WHERE token_hash = ?');
        $statement->execute([hash('sha256', $rollbackToken)]);
        $original = $statement->fetch(PDO::FETCH_ASSOC);
        check(is_array($original) && $original['revoked_at'] === null, 'failed successor issuance leaves the original refresh token active');
        $pdo->exec("DROP TRIGGER `{$triggerName}`");
        $triggerCreated = false;
        $retry = $service->refresh($rollbackToken);
        check(is_string($retry['refresh_token'] ?? null) && $retry['refresh_token'] !== $rollbackToken, 'original refresh token can be retried after successor failure');

        // Upgrade a pre-022 copy, never application tables or frozen history.
        if (strlen($scratchName) > 64) {
            throw new RuntimeException('Auth migration scratch database name exceeds the engine limit.');
        }
        $pdo->exec("CREATE DATABASE `{$scratchName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $scratchCreated = true;
        $scratch = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$scratchName};charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $scratch->exec("CREATE TABLE users LIKE `{$dbName}`.users");
        $scratch->exec('ALTER TABLE users DROP COLUMN credential_version');
        $statement = $scratch->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)');
        $preservedHash = password_hash('MigrationPreserved123!', PASSWORD_DEFAULT);
        $statement->execute(['Existing customer', 'auth-upgrade@example.test', $preservedHash]);
        $migration = (string) file_get_contents($repoRoot . '/database/migrations/022_add_users_credential_version.sql');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            foreach (App\Core\MigrationRunner::executableStatements($migration) as $sql) {
                $result = $scratch->query($sql);
                if ($result instanceof PDOStatement) {
                    $result->closeCursor();
                }
            }
        }
        $upgraded = $scratch->query('SELECT name, password_hash, credential_version FROM users')->fetch(PDO::FETCH_ASSOC);
        check(is_array($upgraded) && $upgraded['name'] === 'Existing customer' && $upgraded['password_hash'] === $preservedHash && (int) $upgraded['credential_version'] === 0, 'migration 022 upgrades existing users idempotently without changing credentials');
        $scratch = null;
    } finally {
        if ($triggerCreated) {
            $pdo->exec("DROP TRIGGER IF EXISTS `{$triggerName}`");
        }
        if ($scratchCreated) {
            $pdo->exec("DROP DATABASE IF EXISTS `{$scratchName}`");
        }
        $delete = $pdo->prepare('DELETE FROM users WHERE id = ?');
        $deleteOutbox = $pdo->prepare("DELETE FROM notification_outbox WHERE aggregate_type = 'user' AND aggregate_id = ?");
        foreach ($fixtureIds as $fixtureId) {
            $deleteOutbox->execute([$fixtureId]);
            $delete->execute([$fixtureId]);
        }
    }
}) ();
