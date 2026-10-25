-- Customer credential epoch. Existing JWTs without a cv claim map to zero;
-- password resets increment it to invalidate all earlier access tokens.
-- Additive and safe to re-run; apply before deploying the consuming API.
USE lucebianca;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'credential_version');
SET @sql := IF(@col_exists = 0, 'ALTER TABLE users ADD COLUMN credential_version INT UNSIGNED NOT NULL DEFAULT 0 AFTER password_reset_expires_at', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
