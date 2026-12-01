-- ============================================================
-- Luce Bianca — Database Schema
-- Engine: InnoDB | Charset: utf8mb4 (full Arabic support)
-- Source: lucebianca-project-full.md, section 4
-- Snapshot for FRESH installs only (current schema, incl. 015–027).
-- Do not replay migrations 001-027 on an empty DB.
-- See database/migrations/README.md for the two supported paths.
-- ============================================================

CREATE DATABASE IF NOT EXISTS lucebianca
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE lucebianca;

-- ------------------------------------------------------------
-- 1) users: customer accounts (Guest Checkout is available, so an account is not required)
-- ------------------------------------------------------------
CREATE TABLE users (
  id                           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name                         VARCHAR(100)  NOT NULL,
  email                        VARCHAR(150)  NOT NULL,
  email_verified               TINYINT(1)    NOT NULL DEFAULT 0, -- 005: 0/1 flag, Google accounts created as 1
  google_id                    VARCHAR(255)  NULL,                -- 004: Google sub, NULL = not linked
  password_hash                VARCHAR(255)  NOT NULL,             -- password_hash() with bcrypt/argon2, never plain text
  phone                        VARCHAR(20)   NULL,
  email_verification_token     VARCHAR(255)  NULL,                -- 005: single-use opaque token, unique
  email_verification_expires_at DATETIME     NULL,                -- 005: 24 h expiry
  password_reset_hash          CHAR(64)      NULL,                -- 017: SHA-256 of one-time reset token, single-use
  password_reset_expires_at    DATETIME      NULL,                -- 017: 1 h expiry
  password_reset_issued_at     DATETIME      NULL,                -- 026: last token issue; per-recipient cooldown anchor
  credential_version           INT UNSIGNED  NOT NULL DEFAULT 0,  -- 022: immediate customer access-token revocation
  created_at                   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_google_id (google_id),
  UNIQUE KEY uq_users_email_verification_token (email_verification_token),
  KEY idx_users_password_reset_hash (password_reset_hash)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 2) admins: admin panel accounts — fully separate from users (security requirement)
-- ------------------------------------------------------------
CREATE TABLE admins (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(100)  NOT NULL,
  email         VARCHAR(150)  NOT NULL,
  password_hash VARCHAR(255)  NOT NULL,
  role          VARCHAR(30)   NOT NULL DEFAULT 'admin',
  created_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_admins_email (email)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 3) categories: product categories
-- ------------------------------------------------------------
CREATE TABLE categories (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(100) NOT NULL,
  slug       VARCHAR(120) NOT NULL,      -- for clean URLs (SEO)
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_categories_slug (slug)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 4) products: the base product (example: "Casual Luxury Tee")
--    meta_title / meta_description are required for SEO (agreed decision)
-- ------------------------------------------------------------
CREATE TABLE products (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name             VARCHAR(150)   NOT NULL,
  slug             VARCHAR(180)   NOT NULL,
  description      TEXT           NULL,
  base_price       DECIMAL(10,2)  NOT NULL,   -- DECIMAL, not FLOAT, to avoid rounding errors in prices
  sale_price       DECIMAL(10,2)  NULL,       -- if set and < base_price, this is the active sale price
  category_id      INT UNSIGNED   NULL,
  is_active        TINYINT(1)     NOT NULL DEFAULT 1,  -- 0 = product paused (hidden from the site without being deleted)
  meta_title       VARCHAR(160)   NULL,
  meta_description VARCHAR(320)   NULL,
  created_at       TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_products_slug (slug),
  KEY idx_products_category (category_id),  -- index: fast filtering by category
  CONSTRAINT fk_products_category FOREIGN KEY (category_id)
    REFERENCES categories(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 5) product_variants: every color/size combination of a product
--    (example: Casual Luxury Tee - Black - M)
--    FIX: added a UNIQUE constraint on (product_id, size, color) to prevent
--    accidentally creating two identical variants for the same product.
-- ------------------------------------------------------------
CREATE TABLE product_variants (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id     INT UNSIGNED   NOT NULL,
  size           VARCHAR(10)    NOT NULL,   -- S, M, L, XL...
  color          VARCHAR(50)    NOT NULL,
  sku            VARCHAR(60)    NOT NULL,   -- unique stock reference
  price          DECIMAL(10,2)  NULL,       -- if NULL, fall back to the product's base_price
  stock_quantity INT UNSIGNED   NOT NULL DEFAULT 0,
  UNIQUE KEY uq_variant_sku (sku),
  UNIQUE KEY uq_variant_combo (product_id, size, color),  -- FIX: no duplicate size/color per product
  KEY idx_variant_product (product_id),     -- index: fast lookup of a product's variants
  CONSTRAINT fk_variant_product FOREIGN KEY (product_id)
    REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 6) product_images: multiple images per product (agreed requirement)
--    is_main = the image shown first on /shop
--    sort_order = display order in the gallery (Swiper.js)
-- ------------------------------------------------------------
CREATE TABLE product_images (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED  NOT NULL,
  image_url  VARCHAR(500)  NOT NULL,  -- Cloudinary URL only, never the image itself
  is_main    TINYINT(1)    NOT NULL DEFAULT 0,
  sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  KEY idx_images_product (product_id),
  CONSTRAINT fk_images_product FOREIGN KEY (product_id)
    REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 7) orders: user_id can be NULL because of Guest Checkout
-- ------------------------------------------------------------
CREATE TABLE orders (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id          INT UNSIGNED  NULL,       -- NULL = guest order, no account
  status           ENUM('pending','processing','shipped','delivered','cancelled')
                     NOT NULL DEFAULT 'pending',
  total_amount     DECIMAL(10,2) NOT NULL,   -- 016: subtotal + shipping (authoritative, server-computed)
  subtotal_amount  DECIMAL(10,2) NOT NULL DEFAULT 0.00, -- 016: lines total before shipping
  shipping_cost    DECIMAL(10,2) NOT NULL DEFAULT 0.00, -- 016: authoritative shipping charged
  coupon_id        INT UNSIGNED  NULL,                -- 021: coupon used (SET NULL on delete; snapshot below survives)
  coupon_code      VARCHAR(40)   NULL,                -- 021: immutable code snapshot at order time
  discount_amount  DECIMAL(10,2) NOT NULL DEFAULT 0.00, -- 021: authoritative coupon discount (capped at subtotal)
  shipping_address VARCHAR(255)  NOT NULL,
  city             VARCHAR(100)  NOT NULL DEFAULT '', -- 013: separate city, default '' for existing rows
  postal_code      VARCHAR(20)   NOT NULL DEFAULT '', -- 013: postal code, default '' for existing rows
  customer_name    VARCHAR(100)  NOT NULL,
  phone            VARCHAR(20)   NOT NULL,
  email            VARCHAR(255)  NULL,                -- 009 truth: VARCHAR(255) NULL (approval: keep, no narrowing)
  lookup_token     VARCHAR(64)   NOT NULL,            -- 015: non-guessable single-purpose token for guest lookup (hex, 64 chars)
  payment_method   ENUM('card','cod','whatsapp') NOT NULL,  -- the agreed-on options
  payment_status   ENUM('pending','paid','failed') NOT NULL DEFAULT 'pending', -- pending until card callback success or admin confirms (COD/WhatsApp are NOT auto-paid)
  payment_tracking_version TINYINT UNSIGNED NOT NULL DEFAULT 0, -- 023: new application orders require a registered attempt
  inventory_released_at DATETIME NULL, -- 020: set once when reserved stock is restored (failed/cancelled/expired); guards idempotent release
  created_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_orders_user (user_id),
  KEY idx_orders_status (status),           -- index: fast filtering in the admin panel
  KEY idx_orders_coupon (coupon_id),        -- 021: coupon reporting / FK support
  UNIQUE KEY uq_orders_lookup_token (lookup_token),
  CONSTRAINT fk_orders_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 8) order_items: line items of each order (product + chosen quantity)
--    price_at_purchase: records the price at purchase time, even if the price
--    changes later.
--    NOTE ON FIX: this table intentionally uses ON DELETE RESTRICT on
--    product_variant_id so a variant that has been ordered can never be
--    hard-deleted. See the "Issues found & fixed" notes below for how this
--    interacts with product_variants' CASCADE rule.
-- ------------------------------------------------------------
CREATE TABLE order_items (
  id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id           INT UNSIGNED  NOT NULL,
  product_variant_id INT UNSIGNED  NOT NULL,
  quantity           SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  price_at_purchase  DECIMAL(10,2) NOT NULL,
  snapshot_version   TINYINT UNSIGNED NOT NULL DEFAULT 0, -- 025: 1 = captured metadata, including a deliberately NULL image
  product_id_at_purchase INT UNSIGNED NULL,
  product_name_at_purchase VARCHAR(150) NULL,
  product_slug_at_purchase VARCHAR(180) NULL,
  sku_at_purchase    VARCHAR(60) NULL,
  size_at_purchase   VARCHAR(10) NULL,
  color_at_purchase  VARCHAR(50) NULL,
  image_url_at_purchase VARCHAR(500) NULL,
  KEY idx_items_order (order_id),
  KEY idx_items_variant (product_variant_id),  -- FIX: explicit index, product lookups by variant stay fast
  CONSTRAINT fk_items_order FOREIGN KEY (order_id)
    REFERENCES orders(id) ON DELETE CASCADE,
  CONSTRAINT fk_items_variant FOREIGN KEY (product_variant_id)
    REFERENCES product_variants(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 9) coupons: discount codes (optional)
-- ------------------------------------------------------------
CREATE TABLE coupons (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code           VARCHAR(40)   NOT NULL,
  discount_type  ENUM('percentage','fixed') NOT NULL,
  discount_value DECIMAL(10,2) NOT NULL,
  expires_at     DATETIME      NULL,
  is_active      TINYINT(1)    NOT NULL DEFAULT 1,
  UNIQUE KEY uq_coupons_code (code)
) ENGINE=InnoDB;

-- 021: orders.coupon_id is declared before this table (fresh-install ordering),
-- so the FK is added here once coupons exists. ON DELETE SET NULL preserves the
-- order's coupon_code + discount_amount snapshots when a coupon is deleted.
ALTER TABLE orders
  ADD CONSTRAINT fk_orders_coupon FOREIGN KEY (coupon_id)
  REFERENCES coupons(id) ON DELETE SET NULL;

-- ------------------------------------------------------------
-- 10) contact_messages: messages from the /contact form
--     is_read: powers the read/unread flag in /admin/messages
-- ------------------------------------------------------------
CREATE TABLE contact_messages (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(100) NOT NULL,
  email      VARCHAR(150) NOT NULL,
  message    TEXT         NOT NULL,
  is_read    TINYINT(1)   NOT NULL DEFAULT 0,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 11) reviews: customer reviews — is_approved gates publishing until admin approves
-- ------------------------------------------------------------
CREATE TABLE reviews (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id  INT UNSIGNED NOT NULL,
  user_id     INT UNSIGNED NULL,
  rating      TINYINT UNSIGNED NOT NULL,  -- 1 to 5
  comment     TEXT         NULL,
  is_approved TINYINT(1)   NOT NULL DEFAULT 0,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_reviews_product (product_id),
  KEY idx_reviews_approved (is_approved), -- 006: optional filter on approval state (MINOR, safe to omit)
  CONSTRAINT fk_reviews_product FOREIGN KEY (product_id)
    REFERENCES products(id) ON DELETE CASCADE,
  CONSTRAINT fk_reviews_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_reviews_rating CHECK (rating BETWEEN 1 AND 5)  -- guards against out-of-range ratings
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 12) wishlist: customer wishlist
-- ------------------------------------------------------------
CREATE TABLE review_submission_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NOT NULL,
  review_id INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_review_submission_review (review_id),
  KEY idx_review_submission_window (user_id, product_id, created_at),
  CONSTRAINT fk_review_submission_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_review_submission_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wishlist (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NOT NULL,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_wishlist_user_product (user_id, product_id),  -- prevents the same product being added twice
  CONSTRAINT fk_wishlist_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_wishlist_product FOREIGN KEY (product_id)
    REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 13) newsletter_subscribers: email signups for offers
-- ------------------------------------------------------------
CREATE TABLE newsletter_subscribers (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email         VARCHAR(150) NOT NULL,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,  -- 0 after unsubscribe; resubscribe flips back to 1
  subscribed_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  unsubscribed_at DATETIME   NULL,
  unsubscribe_count INT UNSIGNED NOT NULL DEFAULT 0, -- 018: audit counter for signed unsubscribes
  UNIQUE KEY uq_newsletter_email (email)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 14) settings: store settings (key-value) — powers /admin/settings
--     All settings (shipping, payment, notifications, SEO...) are stored
--     here and read live by the site.
-- ------------------------------------------------------------
CREATE TABLE settings (
  setting_key   VARCHAR(100) NOT NULL PRIMARY KEY,  -- example: 'shipping_free_threshold'
  setting_value TEXT         NULL,                   -- the value (text, number, or JSON)
  updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 15) product_sizes: centralized catalog for variant sizes
-- ------------------------------------------------------------
CREATE TABLE product_sizes (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(50) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_product_sizes_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 16) product_colors: centralized catalog for variant colors
-- ------------------------------------------------------------
CREATE TABLE product_colors (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(50) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_product_colors_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 17) refresh_tokens: SHA-256 hashed customer refresh tokens (002)
--     Raw token never persisted; token_hash is SHA-256 hex, revocable via revoked_at
-- ------------------------------------------------------------
CREATE TABLE refresh_tokens (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED  NOT NULL,
  token_hash CHAR(64)      NOT NULL,   -- SHA-256 hex digest of the refresh token
  expires_at DATETIME      NOT NULL,   -- when the token stops being valid
  created_at TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at DATETIME      NULL,       -- set on logout/revocation; NULL = still valid
  UNIQUE KEY uq_refresh_tokens_hash (token_hash),
  KEY idx_refresh_tokens_user (user_id),  -- reused by the FK below
  CONSTRAINT fk_refresh_tokens_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 18) admin_refresh_tokens: separate store for admin refresh tokens (003)
--     admins are fully separate from users — see 003 for FK decision
-- ------------------------------------------------------------
CREATE TABLE admin_refresh_tokens (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  admin_id   INT UNSIGNED  NOT NULL,
  token_hash CHAR(64)      NOT NULL,   -- SHA-256 hex digest of the refresh token
  expires_at DATETIME      NOT NULL,   -- when the token stops being valid
  created_at TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at DATETIME      NULL,       -- set on logout/revocation; NULL = still valid
  UNIQUE KEY uq_admin_refresh_tokens_hash (token_hash),
  KEY idx_admin_refresh_tokens_admin (admin_id),
  CONSTRAINT fk_admin_refresh_tokens_admin FOREIGN KEY (admin_id)
    REFERENCES admins(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 19) schema_migrations: append-only record of applied migrations (019)
-- ------------------------------------------------------------
CREATE TABLE schema_migrations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  filename VARCHAR(255) NOT NULL,
  checksum CHAR(64) NOT NULL,
  applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_schema_migrations_filename (filename)
) ENGINE=InnoDB;

-- 20) payment_attempts: persisted references isolate retries and callback replays.
CREATE TABLE payment_attempts (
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
) ENGINE=InnoDB;

-- 21) checkout_requests: atomic order-placement replay protection.
CREATE TABLE checkout_requests (
  idempotency_key_hash CHAR(64) NOT NULL PRIMARY KEY,
  request_hash CHAR(64) NOT NULL,
  order_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_checkout_requests_order (order_id),
  CONSTRAINT fk_checkout_requests_order FOREIGN KEY (order_id)
    REFERENCES orders(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- 22) notification_outbox: durable delivery intent written with its source
--     transaction; a CLI worker owns retries, leases and retention (026).
--     Reset-token payloads are encrypted; no raw recipient or token is stored.
CREATE TABLE notification_outbox (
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
