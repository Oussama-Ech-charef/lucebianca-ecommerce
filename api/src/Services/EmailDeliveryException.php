<?php

namespace App\Services;

/**
 * Classified transactional-email failure.
 *
 * The outbox worker needs to distinguish permanent rejections from transient
 * provider/network failures without parsing log messages. Exception messages
 * never include the provider response body (which may echo recipient data).
 */
final class EmailDeliveryException extends \RuntimeException
{
    /**
     * @param string $errorCode Short stable code safe for logs and SQL.
     * @param bool   $retryable True when another attempt can reasonably succeed.
     * @param bool   $ambiguous True when the provider may already have accepted
     *                          the message (the idempotency key protects retry).
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly bool $retryable,
        public readonly bool $ambiguous = false,
        string $message = 'Email delivery failed.'
    ) {
        parent::__construct($message);
    }
}
