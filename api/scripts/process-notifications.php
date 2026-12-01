<?php

/**
 * Durable notification outbox worker (CLI only).
 *
 * php api/scripts/process-notifications.php
 *     [--batch-size=25] [--max-batches=20] [--lease=900]
 *     [--retention-days=30] [--max-attempts=8]
 *
 * Run this from cron/systemd at a short interval (for example every minute).
 * A MySQL advisory lock guarantees a single worker per database even if the
 * scheduler launches overlapping jobs. The script never installs or enables a
 * scheduler by itself.
 *
 * Exit codes: 0 = healthy (including "another worker is running"),
 *             1 = infrastructure failure or newly dead-lettered messages,
 *             2 = invalid configuration/arguments.
 *
 * Output is intentionally limited to counts: recipients, reset tokens and
 * provider response bodies never appear in cron mail or terminal logs.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require __DIR__ . '/../src/autoload.php';

use App\Core\Database;
use App\Core\Env;
use App\Core\ErrorLogger;
use App\Services\NotificationOutboxWorker;

$program = 'process-notifications';
$testEnvFile = getenv('LB_TEST_ENV_FILE');
if (is_string($testEnvFile) && $testEnvFile !== '' && !is_file($testEnvFile)) {
    fwrite(STDERR, "{$program}: the selected test environment is unavailable.\n");
    exit(2);
}
Env::load(is_string($testEnvFile) && $testEnvFile !== '' && is_file($testEnvFile)
    ? $testEnvFile : __DIR__ . '/../.env');

$boundedInteger = static function (string $value, int $minimum, int $maximum): int {
    $digits = ltrim($value, '0');
    $upper = (string) $maximum;
    if ($value === '' || !ctype_digit($value) || $digits === ''
        || strlen($digits) > strlen($upper)
        || (strlen($digits) === strlen($upper) && strcmp($digits, $upper) > 0)
        || (int) $digits < $minimum) {
        throw new InvalidArgumentException('Invalid notification-worker configuration.');
    }

    return (int) $digits;
};

try {
    date_default_timezone_set((string) Env::get('APP_TIMEZONE', 'Africa/Casablanca'));
    $batchSize = $boundedInteger((string) Env::get('NOTIFICATION_BATCH_SIZE', '25'), 1, 500);
    $maxBatches = $boundedInteger((string) Env::get('NOTIFICATION_MAX_BATCHES', '20'), 1, 100);
    $leaseSeconds = $boundedInteger((string) Env::get('NOTIFICATION_LEASE_SECONDS', '900'), 30, 86400);
    $retentionDays = $boundedInteger((string) Env::get('NOTIFICATION_RETENTION_DAYS', '30'), 1, 3650);
    $maxAttempts = $boundedInteger((string) Env::get('NOTIFICATION_MAX_ATTEMPTS', '8'), 1, 100);

    foreach (array_slice($argv ?? [], 1) as $argument) {
        if ($argument === '--help') {
            echo "Usage: {$program}.php [--batch-size=25] [--max-batches=20] [--lease=900]"
                . " [--retention-days=30] [--max-attempts=8]\n";
            exit(0);
        }
        if (str_starts_with($argument, '--batch-size=')) {
            $batchSize = $boundedInteger(substr($argument, 13), 1, 500);
        } elseif (str_starts_with($argument, '--max-batches=')) {
            $maxBatches = $boundedInteger(substr($argument, 14), 1, 100);
        } elseif (str_starts_with($argument, '--lease=')) {
            $leaseSeconds = $boundedInteger(substr($argument, 8), 30, 86400);
        } elseif (str_starts_with($argument, '--retention-days=')) {
            $retentionDays = $boundedInteger(substr($argument, 17), 1, 3650);
        } elseif (str_starts_with($argument, '--max-attempts=')) {
            $maxAttempts = $boundedInteger(substr($argument, 15), 1, 100);
        } else {
            throw new InvalidArgumentException('Invalid notification-worker argument.');
        }
    }
} catch (Throwable) {
    fwrite(STDERR, "{$program}: invalid configuration or argument. Use --help.\n");
    exit(2);
}

$pdo = null;
$lockName = null;
$lockAcquired = false;
$exitCode = 0;

try {
    $pdo = Database::get();
    $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $lockName = 'lb-notifications:' . substr(hash('sha256', $database), 0, 44);
    $lock = $pdo->prepare('SELECT GET_LOCK(:name, 0)');
    $lock->execute(['name' => $lockName]);
    $acquired = $lock->fetchColumn();
    $lock->closeCursor();
    if ($acquired === '0' || $acquired === 0) {
        echo "Another notification worker is already running.\n";
        exit(0);
    }
    if ((int) $acquired !== 1) {
        throw new RuntimeException('Notification worker lock unavailable.');
    }
    $lockAcquired = true;

    $worker = new NotificationOutboxWorker();
    $stats = $worker->run(
        $batchSize,
        $maxBatches,
        $leaseSeconds,
        $retentionDays,
        $maxAttempts
    );

    if ($stats['claimed'] === 0) {
        echo "No due notifications";
    } else {
        echo "Notifications claimed {$stats['claimed']}: delivered {$stats['delivered']},"
            . " suppressed {$stats['suppressed']}, retried {$stats['retried']},"
            . " dead {$stats['dead']}, expired {$stats['expired']}";
    }
    echo "; cleaned {$stats['cleaned']} terminal rows.\n";

    if ($stats['lost_leases'] > 0) {
        fwrite(STDERR, "{$program}: {$stats['lost_leases']} claim(s) were recovered by another worker.\n");
        $exitCode = 1;
    }
    if ($stats['dead'] > 0) {
        // Newly terminal failures need an operator. Existing dead rows do not
        // fail every subsequent run (they are listed by status, not re-logged).
        fwrite(STDERR, "{$program}: {$stats['dead']} notification(s) moved to dead-letter. Inspect server logs.\n");
        $exitCode = 1;
    }
} catch (Throwable $e) {
    ErrorLogger::logEvent('warning', 'Notification worker failed', null, [
        'exception' => $e::class,
    ]);
    fwrite(STDERR, "{$program}: database or worker failure. See server logs.\n");
    $exitCode = 1;
} finally {
    if ($lockAcquired && $pdo instanceof PDO && $lockName !== null) {
        try {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $release->execute(['name' => $lockName]);
            $release->closeCursor();
        } catch (Throwable) {
            ErrorLogger::logEvent('warning', 'Notification worker lock release failed');
        }
    }
}

exit($exitCode);
