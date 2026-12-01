<?php

namespace App\Repositories;

use PDO;

/**
 * Durable delivery queue (notification_outbox).
 *
 * Rows are created inside the business transaction that owns the triggering
 * change (order placement or reset-token issue). A single CLI worker claims
 * due rows with a short lease, performs the provider call outside any database
 * transaction, then records completion, retry or terminal failure.
 *
 * Concurrency contract:
 * - dedupe_key is unique, so replaying the producing operation cannot create a
 *   second intended message;
 * - claimDue() only takes rows that are due or whose lease has expired, which
 *   also recovers work left behind by a crashed worker;
 * - every completion/failure write is conditional on the claimant, so an
 *   expired claim can never overwrite a newer owner's result.
 *
 * All DATETIME values written here are UTC strings. Keeping one time basis
 * avoids mixing the PHP application timezone (Africa/Casablanca by default)
 * with MySQL's session timezone.
 */
final class NotificationOutboxRepository extends Repository
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_SUPPRESSED = 'suppressed';
    public const STATUS_DEAD = 'dead';

    /** Rows in these states are terminal and eligible for retention cleanup. */
    private const TERMINAL_STATUSES = ['completed', 'suppressed', 'dead'];

    /**
     * Inserts one delivery intent. Returns false when the dedupe key already
     * exists (a deliberate no-op, never an error).
     *
     * @param array{dedupe_key: string, event_type: string,
     *              aggregate_type?: string|null, aggregate_id?: int|null,
     *              payload: string, available_at?: string|null,
     *              expires_at?: string|null} $event
     */
    public function enqueue(array $event): bool
    {
        $dedupeKey = (string) ($event['dedupe_key'] ?? '');
        $eventType = (string) ($event['event_type'] ?? '');
        if (preg_match('/^[a-f0-9]{64}$/D', $dedupeKey) !== 1) {
            throw new \InvalidArgumentException('Notification dedupe keys must be SHA-256 hex.');
        }
        if (preg_match('/^[a-z][a-z0-9_.]{2,39}$/D', $eventType) !== 1) {
            throw new \InvalidArgumentException('Invalid notification event type.');
        }

        $aggregateType = $event['aggregate_type'] ?? null;
        if ($aggregateType !== null
            && (!is_string($aggregateType) || preg_match('/^[a-z][a-z0-9_]{1,19}$/D', $aggregateType) !== 1)) {
            throw new \InvalidArgumentException('Invalid notification aggregate type.');
        }
        $aggregateId = $event['aggregate_id'] ?? null;
        if ($aggregateId !== null && (!is_int($aggregateId) || $aggregateId < 1)) {
            throw new \InvalidArgumentException('Invalid notification aggregate id.');
        }

        $payload = (string) ($event['payload'] ?? '');
        if ($payload === '') {
            throw new \InvalidArgumentException('Notification payload is required.');
        }

        $availableAt = $this->utc($event['available_at'] ?? null);
        $expiresAt = $this->utc($event['expires_at'] ?? null, true);

        $stmt = $this->db->prepare(
            'INSERT INTO notification_outbox
                (dedupe_key, event_type, aggregate_type, aggregate_id, payload,
                 status, attempts, available_at, expires_at)
             VALUES
                (:dedupe_key, :event_type, :aggregate_type, :aggregate_id, :payload,
                 :status, 0, :available_at, :expires_at)
             ON DUPLICATE KEY UPDATE dedupe_key = dedupe_key'
        );
        $stmt->bindValue(':dedupe_key', $dedupeKey);
        $stmt->bindValue(':event_type', $eventType);
        $stmt->bindValue(':aggregate_type', $aggregateType);
        $stmt->bindValue(':aggregate_id', $aggregateId, $aggregateId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':payload', $payload);
        $stmt->bindValue(':status', self::STATUS_PENDING);
        $stmt->bindValue(':available_at', $availableAt);
        $stmt->bindValue(':expires_at', $expiresAt);
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    /**
     * Atomically claims due rows for one worker run.
     *
     * A claim increments attempts. The caller treats attempts >= max as the
     * last permitted provider call; failures at that point become terminal.
     *
     * @return array<int, array<string, mixed>> Claimed rows (including payload).
     */
    public function claimDue(int $limit, string $workerId, int $leaseSeconds): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new \InvalidArgumentException('Notification claim limit out of range.');
        }
        if (preg_match('/^[A-Za-z0-9_.:-]{8,64}$/D', $workerId) !== 1) {
            throw new \InvalidArgumentException('Invalid notification worker id.');
        }
        if ($leaseSeconds < 30 || $leaseSeconds > 86400) {
            throw new \InvalidArgumentException('Notification lease out of range.');
        }
        if ($this->db->inTransaction()) {
            throw new \LogicException('Notification claims must own their transaction.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $lockedUntil = gmdate('Y-m-d H:i:s', time() + $leaseSeconds);

        $this->db->beginTransaction();
        try {
            $claim = $this->db->prepare(
                'UPDATE notification_outbox
                    SET status = :processing,
                        locked_by = :worker,
                        locked_until = :locked_until,
                        attempts = attempts + 1,
                        updated_at = :now
                  WHERE (status = :pending AND available_at <= :due_now)
                     OR (status = :leased AND locked_until < :expired_now)
                  ORDER BY id
                  LIMIT :claim_limit'
            );
            $claim->bindValue(':processing', self::STATUS_PROCESSING);
            $claim->bindValue(':worker', $workerId);
            $claim->bindValue(':locked_until', $lockedUntil);
            $claim->bindValue(':now', $now);
            $claim->bindValue(':pending', self::STATUS_PENDING);
            $claim->bindValue(':due_now', $now);
            $claim->bindValue(':leased', self::STATUS_PROCESSING);
            $claim->bindValue(':expired_now', $now);
            $claim->bindValue(':claim_limit', $limit, PDO::PARAM_INT);
            $claim->execute();

            $rows = $this->db->prepare(
                'SELECT * FROM notification_outbox
                  WHERE status = :processing AND locked_by = :worker
                  ORDER BY id'
            );
            $rows->bindValue(':processing', self::STATUS_PROCESSING);
            $rows->bindValue(':worker', $workerId);
            $rows->execute();
            $claimed = $rows->fetchAll();

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $claimed;
    }

    /**
     * Extends the lease immediately before a provider call. A batch is claimed
     * in one transaction, but a large batch can take longer than the lease; a
     * fresh per-row lease prevents a still-running sender from being reclaimed
     * due to earlier rows in the same batch.
     */
    public function renewLease(int $id, string $workerId, int $leaseSeconds): bool
    {
        if ($leaseSeconds < 30 || $leaseSeconds > 86400) {
            throw new \InvalidArgumentException('Notification lease out of range.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $lockedUntil = gmdate('Y-m-d H:i:s', time() + $leaseSeconds);

        $stmt = $this->db->prepare(
            'UPDATE notification_outbox
                SET locked_until = :locked_until, updated_at = :now
              WHERE id = :id AND status = :processing AND locked_by = :worker'
        );
        $stmt->bindValue(':locked_until', $lockedUntil);
        $stmt->bindValue(':now', $now);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':processing', self::STATUS_PROCESSING);
        $stmt->bindValue(':worker', $workerId);
        $stmt->execute();
        if ($stmt->rowCount() === 1) {
            return true;
        }

        // MySQL reports 0 changed rows when the new lease/updated_at values are
        // identical to the existing ones (for example, claim and renew in the
        // same second). Confirm ownership with an explicit read instead.
        $check = $this->db->prepare(
            'SELECT 1 FROM notification_outbox
              WHERE id = :id AND status = :processing AND locked_by = :worker'
        );
        $check->bindValue(':id', $id, PDO::PARAM_INT);
        $check->bindValue(':processing', self::STATUS_PROCESSING);
        $check->bindValue(':worker', $workerId);
        $check->execute();

        return $check->fetchColumn() !== false;
    }

    /** Records a delivered message and removes its payload immediately. */
    public function markCompleted(int $id, string $workerId): bool
    {
        return $this->finish($id, $workerId, self::STATUS_COMPLETED, null);
    }

    /**
     * Records a deliberately skipped message (toggle disabled, missing
     * recipient, superseded reset token). The short reason is a stable code,
     * never free text or recipient data.
     */
    public function markSuppressed(int $id, string $workerId, string $reason): bool
    {
        $reason = $this->errorCode($reason);

        return $this->finish($id, $workerId, self::STATUS_SUPPRESSED, $reason);
    }

    /** Records terminal failure; payload is cleared so no secret is retained. */
    public function markDead(int $id, string $workerId, string $reason): bool
    {
        $reason = $this->errorCode($reason);
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->db->prepare(
            'UPDATE notification_outbox
                SET status = :dead, payload = NULL, last_error = :reason,
                    completed_at = :completed_at, locked_by = NULL,
                    locked_until = NULL, updated_at = :now
              WHERE id = :id AND status = :processing AND locked_by = :worker'
        );
        $stmt->bindValue(':dead', self::STATUS_DEAD);
        $stmt->bindValue(':reason', $reason);
        $stmt->bindValue(':completed_at', $now);
        $stmt->bindValue(':now', $now);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':processing', self::STATUS_PROCESSING);
        $stmt->bindValue(':worker', $workerId);
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    /** Releases a claim back to pending after a retryable failure. */
    public function markRetry(int $id, string $workerId, string $reason, int $delaySeconds): bool
    {
        $reason = $this->errorCode($reason);
        if ($delaySeconds < 1 || $delaySeconds > 86400) {
            throw new \InvalidArgumentException('Notification retry delay out of range.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $availableAt = gmdate('Y-m-d H:i:s', time() + $delaySeconds);

        $stmt = $this->db->prepare(
            'UPDATE notification_outbox
                SET status = :pending, available_at = :available_at,
                    last_error = :reason, locked_by = NULL, locked_until = NULL,
                    updated_at = :now
              WHERE id = :id AND status = :processing AND locked_by = :worker'
        );
        $stmt->bindValue(':pending', self::STATUS_PENDING);
        $stmt->bindValue(':available_at', $availableAt);
        $stmt->bindValue(':reason', $reason);
        $stmt->bindValue(':now', $now);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':processing', self::STATUS_PROCESSING);
        $stmt->bindValue(':worker', $workerId);
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    /**
     * Terminalizes pending events whose delivery window has closed. Processing
     * rows are included only after their lease expired; an active provider call
     * is never invalidated underneath the worker.
     */
    public function expireOverdue(): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->db->prepare(
            'UPDATE notification_outbox
                SET status = :dead, payload = NULL, last_error = :reason,
                    completed_at = :completed_at, locked_by = NULL,
                    locked_until = NULL, updated_at = :now
              WHERE expires_at IS NOT NULL AND expires_at <= :due
                AND (status = :pending OR (status = :processing AND locked_until < :lease_expired))'
        );
        $stmt->bindValue(':dead', self::STATUS_DEAD);
        $stmt->bindValue(':reason', 'expired');
        $stmt->bindValue(':completed_at', $now);
        $stmt->bindValue(':now', $now);
        $stmt->bindValue(':due', $now);
        $stmt->bindValue(':pending', self::STATUS_PENDING);
        $stmt->bindValue(':processing', self::STATUS_PROCESSING);
        $stmt->bindValue(':lease_expired', $now);
        $stmt->execute();

        return $stmt->rowCount();
    }

    /**
     * Deletes terminal rows after the retention window. Returns the number of
     * rows removed (bounded per call to keep each worker run predictable).
     */
    public function cleanup(int $retentionDays, int $limit = 500): int
    {
        if ($retentionDays < 1 || $retentionDays > 3650) {
            throw new \InvalidArgumentException('Notification retention out of range.');
        }
        if ($limit < 1 || $limit > 5000) {
            throw new \InvalidArgumentException('Notification cleanup limit out of range.');
        }
        $cutoff = gmdate('Y-m-d H:i:s', time() - $retentionDays * 86400);

        $stmt = $this->db->prepare(
            'DELETE FROM notification_outbox
              WHERE status IN (' . implode(',', array_map(
                static fn (string $status): string => "'" . $status . "'",
                self::TERMINAL_STATUSES
            )) . ')
                AND completed_at IS NOT NULL AND completed_at < :cutoff
              ORDER BY id
              LIMIT :cleanup_limit'
        );
        $stmt->bindValue(':cutoff', $cutoff);
        $stmt->bindValue(':cleanup_limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount();
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM notification_outbox WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function findByDedupeKey(string $dedupeKey): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM notification_outbox WHERE dedupe_key = :key LIMIT 1');
        $stmt->bindValue(':key', $dedupeKey);
        $stmt->execute();
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, int> Status => count. */
    public function statusCounts(): array
    {
        $rows = $this->db->query(
            'SELECT status, COUNT(*) AS total FROM notification_outbox GROUP BY status'
        )->fetchAll();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    private function finish(int $id, string $workerId, string $status, ?string $reason): bool
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->db->prepare(
            'UPDATE notification_outbox
                SET status = :status, payload = NULL, last_error = :reason,
                    completed_at = :completed_at, locked_by = NULL,
                    locked_until = NULL, updated_at = :now
              WHERE id = :id AND status = :processing AND locked_by = :worker'
        );
        $stmt->bindValue(':status', $status);
        $stmt->bindValue(':reason', $reason);
        $stmt->bindValue(':completed_at', $now);
        $stmt->bindValue(':now', $now);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':processing', self::STATUS_PROCESSING);
        $stmt->bindValue(':worker', $workerId);
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    /** @param mixed $value */
    private function utc(mixed $value, bool $nullable = false): ?string
    {
        if ($value === null) {
            return $nullable ? null : gmdate('Y-m-d H:i:s');
        }
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) !== 1) {
            throw new \InvalidArgumentException('Notification timestamps must be UTC DATETIME strings.');
        }
        // Reject impossible dates instead of letting MySQL coerce them.
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d H:i:s') !== $value) {
            throw new \InvalidArgumentException('Notification timestamp is invalid.');
        }

        return $value;
    }

    /** Keeps last_error short, stable and free of provider/recipient detail. */
    private function errorCode(string $reason): string
    {
        if (preg_match('/^[a-z0-9_]{1,64}$/D', $reason) !== 1) {
            return 'notification_error';
        }

        return $reason;
    }
}
