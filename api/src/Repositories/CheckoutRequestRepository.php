<?php

namespace App\Repositories;

use App\Core\ConflictException;

/** Checkout retries and order creation commit as one transaction. */
final class CheckoutRequestRepository extends Repository
{
    /** @return array<string, mixed> Locked request row, including a completed order ID. */
    public function claim(string $keyHash, string $requestHash): array
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('Checkout request claims require a transaction.');
        }
        $stmt = $this->db->prepare(
            'INSERT INTO checkout_requests (idempotency_key_hash, request_hash)
             VALUES (:key_hash, :request_hash)
             ON DUPLICATE KEY UPDATE idempotency_key_hash = idempotency_key_hash'
        );
        $stmt->execute(['key_hash' => $keyHash, 'request_hash' => $requestHash]);
        $stmt = $this->db->prepare(
            'SELECT * FROM checkout_requests WHERE idempotency_key_hash = :key_hash FOR UPDATE'
        );
        $stmt->execute(['key_hash' => $keyHash]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new \RuntimeException('Checkout request could not be read.');
        }
        if (!hash_equals((string) $row['request_hash'], $requestHash)) {
            throw new ConflictException('This checkout key was already used for a different order. Start a new checkout.');
        }
        return $row;
    }

    public function complete(string $keyHash, int $orderId): void
    {
        $stmt = $this->db->prepare(
            'UPDATE checkout_requests SET order_id = :order_id
              WHERE idempotency_key_hash = :key_hash AND order_id IS NULL'
        );
        $stmt->execute(['order_id' => $orderId, 'key_hash' => $keyHash]);
        if ($stmt->rowCount() !== 1) {
            throw new ConflictException('The checkout request is already complete.');
        }
    }
}
