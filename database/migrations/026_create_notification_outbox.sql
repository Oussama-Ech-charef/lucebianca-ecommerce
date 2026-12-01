-- Durable notification intent and password-reset recipient cooldown.
--
-- Checkout writes order/customer/admin notification intent in the SAME
-- transaction as the order. Reset requests write the token replacement and
-- their delivery intent together. A separate worker delivers from this table,
-- so provider latency and failures never sit on the HTTP response path.
--
-- payload is JSON produced by the application. Password-reset payloads contain
-- an AES-256-GCM envelope for the raw token; no raw recipient address, token,
-- or email body is stored. Terminal rows have payload cleared by the worker.
--
-- Additive, safe to re-run, and does not alter existing deletion rules.
-- Apply after backup and before deploying code that writes this table.
USE lucebianca;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'password_reset_issued_at');
SET @sql := IF(@col_exists = 0, 'ALTER TABLE users ADD COLUMN password_reset_issued_at DATETIME NULL AFTER password_reset_expires_at', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS notification_outbox (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    dedupe_key     CHAR(64)     NOT NULL,
    event_type     VARCHAR(40)  NOT NULL,
    aggregate_type VARCHAR(20)  NULL,
    aggregate_id   BIGINT UNSIGNED NULL,
    payload        MEDIUMTEXT   NULL,
    status         VARCHAR(16)  NOT NULL DEFAULT 'pending',
    attempts       TINYINT UNSIGNED NOT NULL DEFAULT 0,
    available_at   DATETIME     NOT NULL,
    expires_at     DATETIME     NULL,
    locked_by      VARCHAR(64)  NULL,
    locked_until   DATETIME     NULL,
    last_error     VARCHAR(64)  NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at   DATETIME     NULL,
    UNIQUE KEY uq_notification_outbox_dedupe (dedupe_key),
    KEY idx_notification_outbox_due (status, available_at),
    KEY idx_notification_outbox_lease (status, locked_until),
    KEY idx_notification_outbox_aggregate (aggregate_type, aggregate_id),
    KEY idx_notification_outbox_retention (status, completed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
