-- Immutable order-line identity and image metadata.
--
-- Existing rows can only be backfilled from the CURRENT known catalog.
-- Earlier names, SKUs, attributes or images cannot be recovered from this
-- database because those original values were never stored. The backfill
-- freezes the best-known upgrade-time values; it does not reconstruct history.
--
-- snapshot_version distinguishes captured NULL images from uncaptured legacy
-- rows. Never use COALESCE(image snapshot, live image): a purchase without an
-- image must remain without one when an image is uploaded later.
--
-- Additive, safe to re-run, and retains all existing foreign keys/deletion
-- rules. Backfill only uncaptured rows; retries never overwrite a snapshot.
-- Apply after backup and before deploying the consuming order code. The
-- backfill visits historical order lines, so allow an appropriate maintenance
-- window for a large database. Tests apply this file only to disposable schemas.
USE lucebianca;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'snapshot_version');
SET @sql := IF(@col_exists = 0, 'ALTER TABLE order_items ADD COLUMN snapshot_version TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER price_at_purchase', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'product_id_at_purchase');
SET @sql := IF(@col_exists = 0, 'ALTER TABLE order_items ADD COLUMN product_id_at_purchase INT UNSIGNED NULL AFTER snapshot_version', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'product_name_at_purchase');
SET @sql := IF(@col_exists = 0, 'ALTER TABLE order_items ADD COLUMN product_name_at_purchase VARCHAR(150) NULL AFTER product_id_at_purchase', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'product_slug_at_purchase');
SET @sql := IF(@col_exists = 0, 'ALTER TABLE order_items ADD COLUMN product_slug_at_purchase VARCHAR(180) NULL AFTER product_name_at_purchase', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'sku_at_purchase');
SET @sql := IF(@col_exists = 0, 'ALTER TABLE order_items ADD COLUMN sku_at_purchase VARCHAR(60) NULL AFTER product_slug_at_purchase', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'size_at_purchase');
SET @sql := IF(@col_exists = 0, 'ALTER TABLE order_items ADD COLUMN size_at_purchase VARCHAR(10) NULL AFTER sku_at_purchase', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'color_at_purchase');
SET @sql := IF(@col_exists = 0, 'ALTER TABLE order_items ADD COLUMN color_at_purchase VARCHAR(50) NULL AFTER size_at_purchase', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'image_url_at_purchase');
SET @sql := IF(@col_exists = 0, 'ALTER TABLE order_items ADD COLUMN image_url_at_purchase VARCHAR(500) NULL AFTER color_at_purchase', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE order_items oi
JOIN product_variants v ON v.id = oi.product_variant_id
JOIN products p ON p.id = v.product_id
SET oi.product_id_at_purchase = p.id,
    oi.product_name_at_purchase = p.name,
    oi.product_slug_at_purchase = p.slug,
    oi.sku_at_purchase = v.sku,
    oi.size_at_purchase = v.size,
    oi.color_at_purchase = v.color,
    oi.image_url_at_purchase = (
        SELECT pi.image_url FROM product_images pi
        WHERE pi.product_id = p.id
        ORDER BY pi.is_main DESC, pi.sort_order, pi.id LIMIT 1
    ),
    oi.snapshot_version = 1
WHERE oi.snapshot_version = 0;
