<?php

namespace App\Services;

use App\Repositories\NotificationOutboxRepository;

/**
 * Claims and delivers notification outbox rows.
 *
 * The worker is intentionally single-job: the CLI entry point wraps it in a
 * MySQL advisory lock. Lease-based claims still make crashes recoverable and
 * prevent a stale claimant from overwriting newer state if the lock is bypassed
 * (for example during an operator-run recovery).
 *
 * Retry policy: at most 8 provider attempts per row, exponential backoff from
 * 30 s doubling to a one-hour cap. A retryable ambiguous response (timeout or
 * 5xx) may have produced a provider-side send; the stable Idempotency-Key makes
 * the retry safe within Resend's documented 24-hour key retention. Beyond that
 * window external delivery is at-least-once, not exactly-once.
 */
final class NotificationOutboxWorker
{
    public const MAX_ATTEMPTS = 8;
    public const RETRY_BASE_SECONDS = 30;
    public const RETRY_CAP_SECONDS = 3600;
    public const RETENTION_DAYS = 30;
    public const DEFAULT_LEASE_SECONDS = 900;
    public const DEFAULT_BATCH_SIZE = 25;
    public const DEFAULT_MAX_BATCHES = 20;

    private NotificationOutboxRepository $outbox;
    private NotificationService $notifications;

    public function __construct(
        ?NotificationOutboxRepository $outbox = null,
        ?NotificationService $notifications = null
    ) {
        $this->outbox = $outbox ?? new NotificationOutboxRepository();
        $this->notifications = $notifications ?? new NotificationService();
    }

    /**
     * Processes up to maxBatches claims, then applies terminal retention.
     *
     * @return array{claimed: int, delivered: int, suppressed: int, retried: int,
     *               dead: int, expired: int, cleaned: int, lost_leases: int}
     */
    public function run(
        int $batchSize = self::DEFAULT_BATCH_SIZE,
        int $maxBatches = self::DEFAULT_MAX_BATCHES,
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
        int $retentionDays = self::RETENTION_DAYS,
        int $maxAttempts = self::MAX_ATTEMPTS
    ): array {
        if ($batchSize < 1 || $batchSize > 500
            || $maxBatches < 1 || $maxBatches > 100
            || $maxAttempts < 1 || $maxAttempts > 100
            || $leaseSeconds < 30 || $leaseSeconds > 86400
            || $retentionDays < 1 || $retentionDays > 3650) {
            throw new \InvalidArgumentException('Notification worker configuration is out of range.');
        }

        $workerId = self::newWorkerId();
        $stats = [
            'claimed' => 0,
            'delivered' => 0,
            'suppressed' => 0,
            'retried' => 0,
            'dead' => 0,
            'expired' => 0,
            'cleaned' => 0,
            'lost_leases' => 0,
        ];
        $stats['expired'] = $this->outbox->expireOverdue();

        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $rows = $this->outbox->claimDue($batchSize, $workerId, $leaseSeconds);
            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                $stats['claimed']++;
                $id = (int) $row['id'];
                $attempts = (int) $row['attempts'];
                $eventType = (string) $row['event_type'];

                if ($attempts > $maxAttempts) {
                    $this->finishDead($row, $workerId, 'attempts_exhausted', $stats);
                    continue;
                }
                $expiresAt = $row['expires_at'] ?? null;
                if ($expiresAt !== null && is_string($expiresAt) && $expiresAt !== ''
                    && strtotime($expiresAt . ' UTC') !== false && strtotime($expiresAt . ' UTC') <= time()) {
                    $this->finishDead($row, $workerId, 'expired', $stats);
                    continue;
                }
                // A batch is claimed under one lease. Refresh this row's lease
                // immediately before its provider call so a slow earlier row
                // cannot make an in-flight send reclaimable.
                if (!$this->outbox->renewLease($id, $workerId, $leaseSeconds)) {
                    $stats['lost_leases']++;
                    continue;
                }

                try {
                    $suppression = $this->notifications->deliver($row);
                    if ($suppression === null) {
                        if ($this->outbox->markCompleted($id, $workerId)) {
                            $stats['delivered']++;
                        } else {
                            $stats['lost_leases']++;
                        }
                    } elseif ($this->outbox->markSuppressed($id, $workerId, $suppression)) {
                        $stats['suppressed']++;
                    } else {
                        $stats['lost_leases']++;
                    }
                } catch (EmailDeliveryException $e) {
                    $this->handleFailure($row, $workerId, $e->errorCode, $e->retryable, $attempts, $maxAttempts, $stats);
                } catch (\Throwable $e) {
                    // Exception text is deliberately not logged: provider
                    // responses may echo recipient addresses or message content.
                    $this->handleFailure($row, $workerId, 'unexpected_error', true, $attempts, $maxAttempts, $stats);
                }
            }

            if (count($rows) < $batchSize) {
                break;
            }
            if ($batch + 1 === $maxBatches) {
                // Remaining due work is intentionally left for the next run;
                // bounded batches keep cron duration and lease risk predictable.
                break;
            }
        }

        $stats['cleaned'] = $this->outbox->cleanup($retentionDays);

        return $stats;
    }

    /**
     * Exponential backoff without jitter: 30, 60, 120, ... capped at 1 hour.
     * Deterministic so operators and tests can reason about scheduling.
     */
    public static function retryDelay(int $attempts, int $baseSeconds = self::RETRY_BASE_SECONDS, int $capSeconds = self::RETRY_CAP_SECONDS): int
    {
        $attempts = max(1, $attempts);
        $baseSeconds = max(1, $baseSeconds);
        $capSeconds = max($baseSeconds, $capSeconds);
        $shift = min(20, $attempts - 1);

        return min($capSeconds, $baseSeconds * (2 ** $shift));
    }

    /** @return array{claimed: int, delivered: int, suppressed: int, retried: int, dead: int, expired: int, cleaned: int, lost_leases: int} */
    public function stats(): array
    {
        // Convenience for tests and operational probes; not used while a run
        // is in progress.
        $counts = $this->outbox->statusCounts();

        return [
            'claimed' => 0,
            'delivered' => $counts[NotificationOutboxRepository::STATUS_COMPLETED] ?? 0,
            'suppressed' => $counts[NotificationOutboxRepository::STATUS_SUPPRESSED] ?? 0,
            'retried' => $counts[NotificationOutboxRepository::STATUS_PENDING] ?? 0,
            'dead' => $counts[NotificationOutboxRepository::STATUS_DEAD] ?? 0,
            'expired' => 0,
            'cleaned' => 0,
            'lost_leases' => 0,
        ];
    }

    /** @param array<string, mixed> $row */
    private function handleFailure(
        array $row,
        string $workerId,
        string $errorCode,
        bool $retryable,
        int $attempts,
        int $maxAttempts,
        array &$stats
    ): void {
        $id = (int) $row['id'];
        $errorCode = self::safeErrorCode($errorCode);

        if ($retryable && $attempts < $maxAttempts) {
            $delay = self::retryDelay($attempts);
            if ($this->outbox->markRetry($id, $workerId, $errorCode, $delay)) {
                $stats['retried']++;
            } else {
                $stats['lost_leases']++;
            }
            return;
        }

        $this->finishDead($row, $workerId, $errorCode, $stats);
    }

    /** @param array<string, mixed> $row */
    private function finishDead(array $row, string $workerId, string $errorCode, array &$stats): void
    {
        $id = (int) $row['id'];
        $errorCode = self::safeErrorCode($errorCode);
        if ($this->outbox->markDead($id, $workerId, $errorCode)) {
            $stats['dead']++;
            NotificationService::logDeliveryFailure(
                $id,
                (string) ($row['event_type'] ?? ''),
                $errorCode,
                (int) ($row['attempts'] ?? 0)
            );
        } else {
            $stats['lost_leases']++;
        }
    }

    private static function safeErrorCode(string $code): string
    {
        return preg_match('/^[a-z0-9_]{1,64}$/D', $code) === 1 ? $code : 'notification_error';
    }

    private static function newWorkerId(): string
    {
        $host = (string) (gethostname() ?: 'host');
        $host = (string) preg_replace('/[^A-Za-z0-9_.-]/', '', $host);
        $host = substr($host === '' ? 'host' : $host, 0, 24);

        return substr('notif-' . $host . '-' . bin2hex(random_bytes(10)), 0, 64);
    }
}
