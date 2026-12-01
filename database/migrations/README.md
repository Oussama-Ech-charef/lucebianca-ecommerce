# Database migrations

Numbered, append-only migration files. **This folder, not `../schema.sql`,
is the source of truth going forward.**

## Convention

- `001_initial_schema.sql` — the original full schema (all 14 tables). It is
  frozen: never edit it in place.
- Any new table or column change is a new numbered file, e.g.
  `002_add_refresh_tokens_table.sql`, `003_add_<thing>.sql`, ...
- Migrations are applied in numeric order, once each, and recorded in the
  `schema_migrations` tracking table (see `019` + `api/scripts/migrate.php`
  + `api/src/Core/MigrationRunner.php`). Never delete rows; never rewrite
  history — new changes are new files.
- `api/scripts/migrate.php` executes each pending file statement-by-statement
  in AUTOCOMMIT (no wrapping transaction: MySQL/MariaDB implicitly commit
  DDL). A file is recorded only after ALL its statements succeed; on failure
  the runner stops without recording, so re-running retries the same file.
  Files must therefore stay idempotent (INFORMATION_SCHEMA guards).
- `--dry-run` is fully read-only: it never creates `schema_migrations` and
  never executes anything.
- Databases migrated manually before tracking existed can be adopted with
  `php api/scripts/migrate.php --baseline` after its read-only capability and
  checksum checks pass. Only the complete 026 snapshot contract is supported;
  partial prefixes such as `--baseline=01` are rejected. The runner refuses to execute from scratch
  on a database that already holds tables but no history (override with
  `--force` after a backup).

`../schema.sql` is the **snapshot for FRESH installs only** (23 tables, including the 027 review submission quota). The supported baseline records through 026; then run the migration runner to record/apply 027, which is safe against the already-imported snapshot.

## Two supported paths

1. **Fresh install:** import `database/schema.sql`; before using the tracked runner for later migrations, use the validated `--baseline` adoption described below. Do not replay `001`→`027` as a chain on an empty DB.
2. **Upgrade existing DB:** after a backup, run `php api/scripts/migrate.php --dry-run` to review, then `php api/scripts/migrate.php` to apply pending files in order (tracked). Example: `mysql -u root -p lucebianca < database/migrations/015_add_orders_lookup_token.sql`.
3. **Adopt a manually-migrated DB** (has tables, no `schema_migrations` rows): after verifying the schema already contains the effects, run `php api/scripts/migrate.php --baseline` to record history without executing. Never `--baseline` a database that is missing migrations — the missing schema will surface later as obscure runtime errors.

**Why historical replay on an empty DB is NOT supported:** `010_add_newsletter_status_columns.sql:10` adds a column already created by `008`, so the runner stops at the duplicate instead of silently skipping it. Migration `013` uses `ADD COLUMN IF NOT EXISTS`, documented by [MariaDB](https://mariadb.com/docs/server/reference/sql-statements/data-definition/alter/alter-table) but absent from the [MySQL 8.0 ALTER TABLE grammar](https://dev.mysql.com/doc/refman/8.0/en/alter-table.html); its historical header states the engine support incorrectly. `014` uses guarded statements, but does not automatically bypass a failure in an earlier pending migration. Do not rewrite applied historical files or assume the later repair runs after an earlier failure. Verify the engine and supported adoption path before upgrading.

## How to apply (upgrade)

From the project root, in order, only the files your DB has not yet applied:

```bash
mysqldump -u root -p lucebianca > backup_$(date +%F).sql
php api/scripts/migrate.php --dry-run   # review pending (read-only, touches nothing)
php api/scripts/migrate.php             # apply every pending migration through 027, tracked
# Adopt a manually-migrated DB instead of executing (see path 3 above):
php api/scripts/migrate.php --baseline
# Legacy manual alternative (same order, one file at a time):
# mysql -u root -p lucebianca < database/migrations/014_schema_drift_repairs.sql
# mysql -u root -p lucebianca < database/migrations/015_add_orders_lookup_token.sql
```

`schema_migrations` records filename + SHA-256 so re-runs skip applied files
and warn on drift. Fresh installs use `../schema.sql` (23 tables, including
the notification outbox and review quota). Snapshot adoption must verify migration effects;
recording a baseline alone is not evidence that those effects exist.

### Manual checklist — which migrations has my DB applied?

Run these yourself (read-only) on the host that holds the lucebianca DB:

```sql
-- Tables
SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME;
-- Does it have refresh_tokens / admin_refresh_tokens / product_sizes / product_colors?
SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('refresh_tokens','admin_refresh_tokens','product_sizes','product_colors');

-- Users columns (004/005)
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' ORDER BY ORDINAL_POSITION;
-- Expect google_id, email_verified, email_verification_token, email_verification_expires_at

-- Orders columns (009/013/015/016/020/021)
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' ORDER BY ORDINAL_POSITION;
-- Expect email VARCHAR(255) NULL, lookup_token VARCHAR(64) NOT NULL UNIQUE, city VARCHAR(100) NOT NULL DEFAULT '', postal_code VARCHAR(20) NOT NULL DEFAULT '',
-- subtotal_amount/shipping_cost, inventory_released_at, coupon_id INT UNSIGNED NULL, coupon_code VARCHAR(40) NULL, discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00

-- Coupon link object (021): index + ON DELETE SET NULL FK
SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'idx_orders_coupon';
SELECT CONSTRAINT_NAME, DELETE_RULE, UPDATE_RULE FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND CONSTRAINT_NAME = 'fk_orders_coupon';

-- Newsletter lifecycle (008/010)
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'newsletter_subscribers' ORDER BY ORDINAL_POSITION;

-- Reviews / wishlist indexes
SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reviews' ORDER BY INDEX_NAME;
-- Expect idx_reviews_approved (optional, minor)
SELECT INDEX_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wishlist' ORDER BY INDEX_NAME;
-- wishlist should have ONLY uq_wishlist_user_product — idx_wishlist_user is redundant

-- Products
SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'sale_price';

-- Customer-session epoch (022)
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'credential_version';
-- Expect credential_version INT UNSIGNED NOT NULL DEFAULT 0

-- Payment attempts (023) and idempotent checkout requests (024)
SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('payment_attempts', 'checkout_requests') ORDER BY TABLE_NAME;

-- Immutable order-item snapshots (025)
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME IN ('snapshot_version', 'product_id_at_purchase', 'product_name_at_purchase', 'product_slug_at_purchase', 'sku_at_purchase', 'size_at_purchase', 'color_at_purchase', 'image_url_at_purchase') ORDER BY ORDINAL_POSITION;

-- Notification outbox and password-reset cooldown (026)
SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_outbox';
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'password_reset_issued_at';

-- Durable review quota history (027)
SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'review_submission_events';
```

Compare output to `001`→`027` definitions. If unknown, treat as **unknown**.

## Current catalog

| File | Purpose | Status |
|---|---|---|
| `001_initial_schema.sql` | Full initial schema (14 tables) | applied — frozen |
| `002_add_refresh_tokens_table.sql` | `refresh_tokens` (SHA-256 hashed, revocable) | applied (phase 2) |
| `003_add_admin_refresh_tokens_table.sql` | `admin_refresh_tokens` (admins are a fully separate table — see file for the FK decision) | applied (phase 4) |
| `004_add_users_google_id.sql` | users.google_id (Google sign-in create-or-link) | applied (phase 13) |
| `005_add_users_email_verification.sql` | users email verification token/expiry + flag | applied (phase 16) |
| `006_add_reviews_table.sql` | reviews (moderated product ratings) — CREATE IF NOT EXISTS, adds no-op if reviews exists; intended idx_reviews_approved is missing on migration-path DBs | applied — superseded by 014 for the missing index |
| `007_add_wishlist_table.sql` | wishlist (per-customer saved products) — CREATE IF NOT EXISTS | applied — superseded: idx_wishlist_user is redundant |
| `008_add_newsletter_table.sql` | newsletter_subscribers — CREATE IF NOT EXISTS with is_active + TIMESTAMP unsubscribed_at | applied — conflicts with 010 on fresh replay |
| `009_add_email_to_orders.sql` | orders.email VARCHAR(255) NULL (guest checkout confirmations) — **truth for orders.email** | applied |
| `010_add_newsletter_status_columns.sql` | newsletter_subscribers.is_active/unsubscribed_at DATETIME — fails with Duplicate column after 008; do not replay on empty DB | applied — history preserved, not idempotent |
| `011_add_sale_price_to_products.sql` | products.sale_price DECIMAL(10,2) NULL | applied |
| `012_add_product_sizes_colors_tables.sql` | product_sizes / product_colors catalog tables | applied |
| `013_add_city_postal_to_orders.sql` | orders.city and postal_code; uses engine-specific ADD COLUMN IF NOT EXISTS | historical file/header retained; verify engine compatibility before execution; 014 does not bypass an earlier failure |
| `014_schema_drift_repairs.sql` | Drift repairs for 006/007/008/010/013 portability + snapshot alignment; INFORMATION_SCHEMA+PREPARE, re-runnable, **UNTESTED** (no DB execution) | applied — after backup |
| `015_add_orders_lookup_token.sql` | orders.lookup_token VARCHAR(64) NOT NULL UNIQUE — non-guessable guest lookup token (64 hex, 256-bit), backfilled via UUID, INFORMATION_SCHEMA guarded, **UNTESTED** | applied — current dev DB; verify/apply after backup elsewhere |
| `016_add_orders_shipping_breakdown.sql` | orders.subtotal_amount + shipping_cost (authoritative totals, backfilled subtotal=total) — INFORMATION_SCHEMA guarded, re-runnable | applied — current dev DB; verify/apply after backup elsewhere |
| `017_add_password_reset_to_users.sql` | users.password_reset_hash (SHA-256) + password_reset_expires_at (1 h, single-use) + index | applied — current dev DB; verify/apply after backup elsewhere |
| `018_add_newsletter_unsubscribe_audit.sql` | newsletter_subscribers.unsubscribe_count audit (tokens are stateless HMAC, no PII stored) | applied — current dev DB; verify/apply after backup elsewhere |
| `019_create_schema_migrations.sql` | schema_migrations tracking table (filename + checksum, append-only) + `api/scripts/migrate.php` runner | applied — runner creates if missing |
| `020_add_orders_inventory_released.sql` | orders.inventory_released_at DATETIME NULL (durable idempotent-release marker; additive, re-runnable) | applied — current dev DB; verify/apply after backup elsewhere |
| `021_add_orders_coupon_fields.sql` | orders.coupon_id (nullable FK, ON DELETE SET NULL) + coupon_code snapshot + discount_amount; index `idx_orders_coupon`; INFORMATION_SCHEMA guarded, additive, re-runnable | applied — current dev DB (columns/index/FK verified 2026-10-19); verify/apply after backup elsewhere |
| `022_add_users_credential_version.sql` | users.credential_version epoch (password reset revokes earlier access tokens); INFORMATION_SCHEMA guarded, additive, re-runnable | present in schema snapshot; verify/apply after backup elsewhere |
| `023_add_payment_attempts.sql` | orders.payment_tracking_version + payment_attempts table (gateway attempts, reconciliation state); additive, re-runnable | present in schema snapshot; verify/apply after backup elsewhere |
| `024_create_checkout_requests.sql` | checkout_requests idempotency-key/request hashes linked to orders; additive, re-runnable | present in schema snapshot; verify/apply after backup elsewhere |
| `025_add_order_item_snapshots.sql` | order_items immutable identity/image snapshots + snapshot_version (backfill uses current catalog only); additive, re-runnable | present in schema snapshot; verify/apply after backup elsewhere |
| `026_create_notification_outbox.sql` | notification_outbox (unique dedupe, lease/retry/dead-letter/retention indexes) + users.password_reset_issued_at cooldown anchor; INFORMATION_SCHEMA guarded, additive, re-runnable | applied to the local development database on 2026-11-03 after backup; other environments unverified |
| `027_review_submission_quota.sql` | rolling review-submission history, per customer and product, with recent-review backfill | applied to the local development database on 2026-11-03 after backup; other environments unverified |

Status in this catalog is environment-specific. It was verified read-only on
2026-10-19 for the then-current development database: `schema_migrations` records
`001`–`021`, and `orders` has the three `021` columns, `idx_orders_coupon`, and
`fk_orders_coupon` with `ON DELETE SET NULL`. On 2026-11-03, the local database
was backed up and migrations 026 and 027 were applied. A subsequent read-only
check verified their tables, reset anchor and tracking entries; dry-run showed
no pending migrations. This does not establish the state of another environment.
Always verify each deployment database independently with the checklist above.
