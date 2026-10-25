<?php

/**
 * Bounded, idempotent reservation cleanup.
 *
 * php api/scripts/expire-unconfirmed-orders.php [--minutes=30] [--hours=48]
 *     [--batch-size=100] [--max-batches=10]
 *
 * Card expiry uses the latest attempt's age and verifies Stripe closure.
 * Unconfirmed COD/WhatsApp orders use UNCONFIRMED_ORDER_TTL_HOURS (default
 * 48); cancelling their fulfillment does not mark their payment failed.
 * Each atomic service method rechecks status, payment, age and inventory.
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
use App\Services\OrderService;

$cardOnly = defined('LB_EXPIRY_CARD_ONLY') && LB_EXPIRY_CARD_ONLY === true;
$program = $cardOnly ? 'expire-card-pending' : 'expire-unconfirmed-orders';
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
        throw new InvalidArgumentException('Invalid expiry configuration.');
    }
    return (int) $digits;
};
try {
    $timezone = new DateTimeZone((string) Env::get('APP_TIMEZONE', 'Africa/Casablanca'));
    date_default_timezone_set($timezone->getName());
    $minutes = 30;
    $hours = $boundedInteger((string) Env::get('UNCONFIRMED_ORDER_TTL_HOURS', '48'), 1, intdiv(PHP_INT_MAX, 60));
    $batchSize = 100;
    $maxBatches = 10;
    foreach (array_slice($argv ?? [], 1) as $argument) {
        if ($argument === '--help') {
            echo "Usage: {$program}.php [--minutes=30] [--hours=48] [--batch-size=100] [--max-batches=10]\n";
            exit(0);
        }
        if (str_starts_with($argument, '--minutes=')) {
            $minutes = $boundedInteger(substr($argument, 10), 5, PHP_INT_MAX);
        } elseif (str_starts_with($argument, '--hours=')) {
            $hours = $boundedInteger(substr($argument, 8), 1, intdiv(PHP_INT_MAX, 60));
        } elseif (str_starts_with($argument, '--batch-size=')) {
            $batchSize = $boundedInteger(substr($argument, 13), 1, 500);
        } elseif (str_starts_with($argument, '--max-batches=')) {
            $maxBatches = $boundedInteger(substr($argument, 14), 1, 100);
        } else {
            throw new InvalidArgumentException('Invalid expiry argument.');
        }
    }
} catch (Throwable) {
    fwrite(STDERR, "{$program}: invalid configuration or argument. Use --help.\n");
    exit(2);
}

try {
    $pdo = Database::get();
    $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $jobLock = 'lb-expiry:' . substr(hash('sha256', $database), 0, 50);
    $lock = $pdo->prepare('SELECT GET_LOCK(:name, 0)');
    $lock->execute(['name' => $jobLock]);
    $acquired = $lock->fetchColumn();
    if ($acquired === '0' || $acquired === 0) {
        echo "Another reservation-expiry job is already running.\n";
        exit(0);
    }
    if ((int) $acquired !== 1) {
        throw new RuntimeException('Expiry lock unavailable.');
    }
} catch (Throwable) {
    ErrorLogger::logEvent('warning', 'Reservation-expiry cron failure: database or job lock unavailable');
    fwrite(STDERR, "{$program}: database unavailable.\n");
    exit(1);
}

$exitCode = 0;
try {
    // Freeze the upper ID bound so this run never chases newly created orders.
    try {
        $upperId = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM orders')->fetchColumn();
        $cardAge = "o.payment_method = 'card' AND COALESCE(
            (SELECT pa.created_at FROM payment_attempts pa WHERE pa.order_id = o.id ORDER BY pa.id DESC LIMIT 1),
            o.created_at) <= DATE_SUB(NOW(), INTERVAL :minutes MINUTE)";
        $methodAge = $cardOnly ? $cardAge : "({$cardAge}) OR
            (o.payment_method IN ('cod', 'whatsapp') AND o.created_at <= DATE_SUB(NOW(), INTERVAL :hours HOUR))";
        $candidates = $pdo->prepare("SELECT o.id, o.payment_method FROM orders o
            WHERE o.id > :after_id AND o.id <= :upper_id
              AND o.status = 'pending' AND o.payment_status = 'pending'
              AND o.inventory_released_at IS NULL AND ({$methodAge})
            ORDER BY o.id LIMIT :batch_size");
    } catch (Throwable) {
        ErrorLogger::logEvent('warning', 'Reservation-expiry cron failure: candidate lookup failed');
        fwrite(STDERR, "{$program}: candidate lookup failed.\n");
        $exitCode = 1;
        $candidates = null;
    }

    if ($candidates !== null) {
        $service = new OrderService();
        $afterId = 0;
        $visited = 0;
        $expired = 0;
        $skipped = 0;
        $failed = 0;
        $limitReached = false;
        for ($batch = 0; $batch < $maxBatches; $batch++) {
            try {
                $candidates->bindValue(':after_id', $afterId, PDO::PARAM_INT);
                $candidates->bindValue(':upper_id', $upperId, PDO::PARAM_INT);
                $candidates->bindValue(':minutes', $minutes, PDO::PARAM_INT);
                if (!$cardOnly) {
                    $candidates->bindValue(':hours', $hours, PDO::PARAM_INT);
                }
                $candidates->bindValue(':batch_size', $batchSize, PDO::PARAM_INT);
                $candidates->execute();
                $orders = $candidates->fetchAll(PDO::FETCH_ASSOC);
                $candidates->closeCursor();
            } catch (Throwable) {
                ErrorLogger::logEvent('warning', 'Reservation-expiry cron failure: candidate lookup failed');
                fwrite(STDERR, "{$program}: candidate lookup failed.\n");
                $exitCode = 1;
                break;
            }
            if ($orders === []) {
                break;
            }
            foreach ($orders as $candidate) {
                $id = (int) $candidate['id'];
                $afterId = $id;
                $visited++;
                try {
                    $released = $candidate['payment_method'] === 'card'
                        ? $service->expireStaleCardOrder($id, $minutes)
                        : $service->expireUnconfirmedOfflineOrder($id, $hours);
                    if ($released) {
                        $expired++;
                        echo "Expired order #{$id} (cancelled + stock restored).\n";
                    } else {
                        $skipped++;
                        echo "Skipped order #{$id} (already handled concurrently or no longer stale).\n";
                    }
                } catch (Throwable) {
                    $failed++;
                    ErrorLogger::logEvent('warning', 'Reservation-expiry order transition failed', null, ['order_id' => $id]);
                    fwrite(STDERR, "Failed to expire order #{$id}; inventory was retained. See server logs.\n");
                }
            }
            if (count($orders) < $batchSize) {
                break;
            }
            $limitReached = $batch + 1 === $maxBatches;
        }
        if ($visited === 0 && $exitCode === 0) {
            echo $cardOnly ? "No stale card-pending orders (window {$minutes}m).\n"
                : "No stale unconfirmed orders (card {$minutes}m; COD/WhatsApp {$hours}h).\n";
        } elseif ($visited > 0) {
            echo "Expired {$expired}/{$visited} orders ({$skipped} skipped as already handled, {$failed} failed).\n";
        }
        if ($limitReached) {
            echo "Candidate batch limit reached; additional eligible orders may remain for the next run.\n";
        }
        if ($failed > 0) {
            $exitCode = 1;
        }
    }
} catch (Throwable) {
    ErrorLogger::logEvent('warning', 'Reservation-expiry cron failure');
    fwrite(STDERR, "{$program}: expiry could not complete. See server logs.\n");
    $exitCode = 1;
} finally {
    try {
        $unlock = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
        $unlock->execute(['name' => $jobLock]);
    } catch (Throwable) {
        // Connection closure releases the job lock automatically.
    }
}
exit($exitCode);

