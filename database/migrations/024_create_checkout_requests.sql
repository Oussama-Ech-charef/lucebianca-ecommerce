-- Durable checkout idempotency. Request/key hashes contain no raw customer
-- fields or credentials. The order link commits with the stock reservation.
-- Additive and safe to re-run; apply before deploying the consuming API.
USE lucebianca;

CREATE TABLE IF NOT EXISTS checkout_requests (
    idempotency_key_hash CHAR(64) NOT NULL,
    request_hash CHAR(64) NOT NULL,
    order_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (idempotency_key_hash),
    KEY idx_checkout_requests_order (order_id),
    CONSTRAINT fk_checkout_requests_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
