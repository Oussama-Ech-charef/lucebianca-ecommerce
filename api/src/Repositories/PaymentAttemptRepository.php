<?php

namespace App\Repositories;

use App\Core\ConflictException;
use App\Core\Env;

/** Payment-attempt writes share the owning order transaction and lock order. */
final class PaymentAttemptRepository extends Repository
{
    public function create(int $orderId, string $amount): array
    {
        $reference = 'LB-' . $orderId . '-' . time() . random_int(100000000, 999999999);
        $provider = (string) Env::get('PAYMENT_PROVIDER', 'stripe');
        if (!in_array($provider, ['stripe', 'cmi'], true)) {
            throw new \RuntimeException('Unsupported payment provider.');
        }
        return $this->insert($orderId, $amount, $reference, $provider);
    }

    /** Adopt only a verified legacy callback, while holding its order lock. */
    public function createLegacy(int $orderId, string $amount, string $reference): array
    {
        return $this->insert($orderId, $amount, $reference, 'cmi');
    }

    private function insert(int $orderId, string $amount, string $reference, string $provider): array
    {
        $stmt = $this->db->prepare(
            "INSERT INTO payment_attempts (order_id, reference, amount, currency, provider, status)
             VALUES (:order_id, :reference, :amount, :currency, :provider, 'pending')"
        );
        $stmt->execute(['order_id' => $orderId, 'reference' => $reference, 'amount' => $amount,
            'currency' => $provider === 'stripe' ? 'mad' : '504', 'provider' => $provider]);
        return $this->findByReference($reference) ?? throw new \RuntimeException('Payment attempt could not be read.');
    }

    /** Immutable binding; both request-response and verified webhook may win. */
    public function bindProviderReference(string $reference, string $sessionId, ?int $expiresAt = null): void
    {
        $this->withLockedReference($reference, function (array $attempt) use ($sessionId, $expiresAt): void {
            if ($attempt['provider'] !== 'stripe' || ($attempt['provider_reference'] !== null && $attempt['provider_reference'] !== $sessionId)) {
                throw new ConflictException('The payment attempt belongs to another provider session.');
            }
            $stmt = $this->db->prepare('UPDATE payment_attempts SET provider_reference = :session,
                provider_expires_at = COALESCE(provider_expires_at, :expires) WHERE id = :id');
            $stmt->execute(['session' => $sessionId, 'expires' => $expiresAt === null ? null : date('Y-m-d H:i:s', $expiresAt), 'id' => $attempt['id']]);
        });
    }

    /** Money received after release requires explicit reconciliation, never resurrection. */
    public function markReconciliationRequired(string $reference, string $reason, ?string $transactionId = null): void
    {
        $this->withLockedReference($reference, function (array $attempt) use ($reason, $transactionId): void {
            $stmt = $this->db->prepare('UPDATE payment_attempts SET reconciliation_required = 1,
                reconciliation_reason = :reason, transaction_id = COALESCE(transaction_id, :transaction) WHERE id = :id');
            $stmt->execute(['reason' => $reason, 'transaction' => $transactionId, 'id' => $attempt['id']]);
        });
    }

    private function withLockedReference(string $reference, callable $operation): void
    {
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }
        try {
            $lookup = $this->findByReference($reference, false);
            if ($lookup === null) {
                throw new ConflictException('Payment attempt not found.');
            }
            $lock = $this->db->prepare('SELECT id FROM orders WHERE id = :id FOR UPDATE');
            $lock->execute(['id' => $lookup['order_id']]);
            $lock->fetchColumn();
            $attempt = $this->findByReference($reference);
            if ($attempt === null) {
                throw new ConflictException('Payment attempt not found.');
            }
            $operation($attempt);
            if ($ownsTransaction) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function latestForOrder(int $orderId, bool $forUpdate = true): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM payment_attempts WHERE order_id = :order_id ORDER BY id DESC LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute(['order_id' => $orderId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function findByReference(string $reference, bool $forUpdate = true): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM payment_attempts WHERE reference = :reference LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute(['reference' => $reference]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function complete(int $id, string $status, ?string $transactionId = null): void
    {
        if (!in_array($status, ['paid', 'failed', 'cancelled', 'expired'], true)) {
            throw new \InvalidArgumentException('Invalid payment attempt outcome.');
        }
        $stmt = $this->db->prepare('SELECT status, transaction_id FROM payment_attempts WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new ConflictException('Payment attempt not found.');
        }
        if ($row['status'] !== 'pending' && $row['status'] !== $status) {
            throw new ConflictException('The payment attempt is already complete.');
        }
        $transactionId = $transactionId !== null && trim($transactionId) !== '' ? trim($transactionId) : null;
        if ($row['transaction_id'] !== null && $transactionId !== null && $row['transaction_id'] !== $transactionId) {
            throw new ConflictException('The payment attempt has a different transaction reference. Reconciliation is required.');
        }
        $stmt = $this->db->prepare(
            'UPDATE payment_attempts SET status = :status,
             transaction_id = COALESCE(transaction_id, :transaction_id),
             completed_at = COALESCE(completed_at, NOW()) WHERE id = :id'
        );
        $stmt->execute(['status' => $status, 'transaction_id' => $transactionId, 'id' => $id]);
    }
}
