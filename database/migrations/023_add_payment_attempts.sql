-- Persist gateway attempts. Existing orders retain version zero so their first
-- verified pre-upgrade callback can be adopted. New code explicitly opts in.
USE lucebianca;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'payment_tracking_version');
SET @sql := IF(@col_exists = 0, 'ALTER TABLE orders ADD COLUMN payment_tracking_version TINYINT UNSIGNED NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS payment_attempts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id INT UNSIGNED NOT NULL,
  reference VARCHAR(80) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  currency CHAR(3) NOT NULL DEFAULT '504',
  provider ENUM('cmi','stripe') NOT NULL DEFAULT 'cmi',
  provider_reference VARCHAR(255) NULL,
  provider_expires_at DATETIME NULL,
  reconciliation_required TINYINT(1) NOT NULL DEFAULT 0,
  reconciliation_reason VARCHAR(100) NULL,
  status ENUM('pending','paid','failed','cancelled','expired') NOT NULL DEFAULT 'pending',
  transaction_id VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_at DATETIME NULL,
  UNIQUE KEY uq_payment_attempt_reference (reference),
  UNIQUE KEY uq_payment_provider_reference (provider, provider_reference),
  KEY idx_payment_attempt_order (order_id, id),
  CONSTRAINT fk_payment_attempt_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
