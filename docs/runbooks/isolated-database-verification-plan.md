# Isolated database verification plan

Status: proposed procedure. No command in this document has been executed as
part of this planning work. It does not authorize a database connection,
account/database creation, schema load, migration, fixture insertion, test, or
cleanup.

This plan applies only to a new disposable local MySQL or MariaDB target. It
does not establish production readiness or validate any existing development
database.

## Non-negotiable boundaries

- Never read `api/.env` or reuse its credentials for verification.
- Never use a root, global-privilege, shared, development, production, or
  backup-derived account/database.
- Use generated synthetic data only; never use customer, provider, token, or
  production-export data.
- Keep reports and redacted plans under a unique project-local
  `tmp/database-verification/<run-id>/` directory. Do not write test output to
  normal application storage.
- Stop immediately on an identity, account, host, port, transport, database
  name, engine, manifest, checksum, or authorization mismatch. Do not retry
  against a different target automatically.

## Stage 1 - read-only environment inspection

This stage is separately authorized and uses an explicitly approved local
provisioning connection. It happens before a test database exists, so it does
not use `DATABASE()` as proof of a target. The operator records the intended
local TCP host, port, server host name, engine flavor/version, run ID, and
future database/account names in the authorization record.

Proposed, not executed, inspection command (the defaults file is an
operator-supplied temporary credential file and must not be committed):

```text
mysql --defaults-extra-file=<approved-provisioner.cnf> --protocol=TCP --host=<approved-local-ip> --port=<approved-port> --database=information_schema --batch --skip-column-names --execute="SELECT CURRENT_USER(), USER(), @@hostname, @@port, @@version, @@version_comment"
```

The command may proceed to provisioning only if all returned values match the
authorization record. A DNS name is not accepted in place of the approved IP;
the explicit TCP transport avoids silently selecting a local socket. Never
print the defaults-file content or password.

## Stage 2 - authorized local provisioning

The provisioning account is distinct from the runtime test account and exists
only because account/database creation needs elevated authority. The runtime
account receives no global privileges. Use a fresh name with this exact shape:

```text
database: lb_verify_<approved-run-id>
account:  lb_verify_<approved-run-id>@127.0.0.1
```

`<approved-run-id>` is generated for one run and contains only ASCII letters,
digits, and underscores. The operator verifies it is not an existing
application database before authorization.

Proposed SQL, to be issued only after Stage 1 succeeds and explicit
provisioning approval is granted:

```sql
CREATE DATABASE `lb_verify_<approved-run-id>`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'lb_verify_<approved-run-id>'@'127.0.0.1'
  IDENTIFIED BY '<operator-supplied-secret>';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX,
      REFERENCES, CREATE TEMPORARY TABLES, LOCK TABLES
  ON `lb_verify_<approved-run-id>`.*
  TO 'lb_verify_<approved-run-id>'@'127.0.0.1';
```

The scoped `DROP` privilege is needed only if an explicitly approved test
requires dropping tables inside this disposable schema; it is not a global
grant and does not authorize dropping arbitrary databases. If a planned phase
does not need it, omit it. Do not grant `CREATE USER`, `GRANT OPTION`, global
`CREATE`, global `DROP`, or wildcard database privileges to the runtime
account.

## Stage 3 - dedicated-account identity gate

After provisioning, connect with the dedicated account through the approved
TCP IP and port and select the new database. Before schema initialization or
any write, execute this read-only query and preserve only redacted output:

```sql
SELECT
  DATABASE() AS database_name,
  CURRENT_USER() AS authenticated_account,
  USER() AS connection_claim,
  @@hostname AS server_host,
  @@port AS server_port,
  @@version AS server_version,
  @@version_comment AS server_flavor;
```

All conditions below are mandatory:

1. the client command used `--protocol=TCP`, the exact approved IP, and the
   exact approved port;
2. `DATABASE()` equals `lb_verify_<approved-run-id>` exactly;
3. `CURRENT_USER()` equals the approved dedicated account/host grant exactly;
4. returned host, port, engine flavor, and version equal the Stage 1 record;
5. the database name matches the reserved prefix and the run ID; and
6. the report directory is the unique approved project-local output path.

Failure of any one condition is a hard stop. The runner must not fall back to
`api/.env`, default `root`, default port, default database, DNS, or another
account. It must not create a substitute target.

## Stage 4 - separately authorized schema initialization and synthetic tests

### Test-runner safety findings

Current evidence from `api/tests/run-api-tests.php`:

- it parses `api/.env` when `LB_TEST_DB_*` values are absent and defaults the
  user to `root`;
- it allows host, port, account, password, and target overrides, with only a
  `lucebianca_test*` target-name guard;
- it opens an administrative connection without a database and executes
  `DROP DATABASE IF EXISTS` followed by `CREATE DATABASE`;
- it rewrites the snapshot's `CREATE DATABASE`/`USE lucebianca` directives in
  memory, loads the snapshot, writes fixtures, and creates/drops additional
  scratch databases; and
- it writes reports under `api/storage/test-reports` and creates temporary
  environment files containing the test credential.

The namespace guard is useful but insufficient: a name prefix does not prove
the server, port, transport, account, or credential source. The existing
runner therefore must not be used for this plan until it is hardened and
separately verified.

### Required fail-closed runner design

Create a future dedicated verification runner rather than extending the
current destructive API runner implicitly. Before it opens PDO, it must:

1. require all connection fields from a dedicated verification-only input
   source; reject missing values and never parse `api/.env`;
2. require an exact approved run ID, explicit `tcp` transport, test database
   name, TCP IP, port, and
   expected `CURRENT_USER()` value; reject defaults, `root`, and accounts not
   matching the dedicated-account convention;
3. connect only to the named database (not an administrative no-database DSN)
   and run the Stage 3 identity query before emitting any DDL/DML;
4. restrict reports to `tmp/database-verification/<run-id>/` beneath the
   supplied project root, reject an
   existing nonempty directory, redact connection data, and remove temporary
   credential material only after report creation; and
5. reject `CREATE DATABASE`, `DROP DATABASE`, `CREATE USER`, `DROP USER`,
   `GRANT`, `REVOKE`, and unexpected `USE` directives in schema/test inputs.

Schema initialization needs a separate approved loader because the current
snapshot contains `CREATE DATABASE IF NOT EXISTS lucebianca` and `USE
lucebianca`. That loader must parse and reject all database-level directives
except the two exact, expected snapshot directives it removes before sending
schema-scoped statements to the already-verified connection. Any source
change, additional directive, unresolved `lucebianca` reference, or parser
ambiguity must fail closed. The normal API test runner's dynamic scratch
database creation is out of scope for the first isolated verification phase.

### Database-free protection tests to implement before authorization

The proposed pure tests require no PDO connection and must cover:

- missing verification-only field, `.env` fallback attempt, `root`, wrong
  account format, unsupported host/port, database-prefix/run-ID mismatch, and
  report directory outside the approved root;
- identity result with wrong database, account, host, port, engine, or blank
  `DATABASE()`; each must produce an explicit rejection and no execution
  decision;
- snapshot loader inputs containing `CREATE/DROP DATABASE`, `CREATE/DROP
  USER`, `GRANT`, `REVOKE`, unexpected `USE`, or an unresolved `lucebianca`
  directive; and
- accepted synthetic verification configuration and exactly the permitted
  snapshot directives after removal.

These tests prove only decision logic. They do not prove account privileges,
PDO transport, server metadata, snapshot execution, or cleanup.

The current database-free configuration foundation implements the explicit
transport and project-local output-root checks. It still does not open PDO, so
actual connection transport and server identity remain Stage 3 checks.

## Stage 5 - separately authorized cleanup

The runtime account must not delete its database. Cleanup uses the approved
provisioner only after test evidence has been retained and a separate cleanup
authorization names the exact database/account. Re-run Stage 1 identity
verification immediately before cleanup. Retain redacted reports and delete
only the authorized `lb_verify_<approved-run-id>` database and matching
account. A failed cleanup is reported; it is never redirected to a different
target.

## ISSUE-043 - baseline capability gate

### Current unsafe ordering

`MigrationRunner::baseline()` currently calls `ensureTrackingTable()` first,
then obtains pending migrations and writes each filename/checksum. This means
baseline can mutate `schema_migrations` before proving the target schema. The
future design must perform all discovery and validation through a read-only
connection phase before `ensureTrackingTable()`, `recordApplied()`, or any
other write. It must not automatically baseline a manually migrated schema.

### Versioned capability manifest

The manifest is immutable source data keyed by the highest claimed migration
filename and by the SHA-256 checksum set from `database/migrations`. It must
represent only committed historical files and the current snapshot; it must
not modify migrations or their checksums.

| Range | Metadata capability required for a claim at that range |
|---|---|
| 001 | Initial tables: users, admins, categories, products, product_variants, product_images, orders, order_items, coupons, contact_messages, reviews, wishlist, newsletter_subscribers and settings; their primary/unique keys and initial foreign keys. |
| 002-003 | refresh_tokens and admin_refresh_tokens with hash uniqueness and account foreign keys. |
| 004-005 | users Google identity and email-verification columns/indexes. |
| 006-008 | reviews, wishlist and newsletter table/index/foreign-key contracts (the snapshot is the authoritative final shape). |
| 009-011 | nullable orders.email, newsletter status fields, and products.sale_price. |
| 012 | product_sizes and product_colors tables with unique names. |
| 013 | orders.city and orders.postal_code with their final type/null/default contract. |
| 014 | final repaired metadata for prior schema drift, including catalog support structures. |
| 015 | orders.lookup_token and uq_orders_lookup_token. |
| 016 | orders.subtotal_amount and shipping_cost. |
| 017-018 | users password-reset columns/index and newsletter unsubscribe audit column. |
| 019 | schema_migrations shape and uq_schema_migrations_filename, if history already exists. |
| 020 | orders.inventory_released_at. |
| 021 | orders coupon columns, idx_orders_coupon, and fk_orders_coupon -> coupons with ON DELETE SET NULL. |
| 022 | users.credential_version. |
| 023 | orders.payment_tracking_version; payment_attempts table, keys and order foreign key. |
| 024 | checkout_requests table, primary/index keys and order foreign key. |
| 025 | all order_items snapshot columns and their final types/nullability. |
| 026 | users.password_reset_issued_at and notification_outbox table with dedupe and due/lease/aggregate/retention indexes. |

The comparator reads only `INFORMATION_SCHEMA.TABLES`, `COLUMNS`,
`STATISTICS`, `KEY_COLUMN_USAGE`, and `REFERENTIAL_CONSTRAINTS` scoped to
`DATABASE()`. It validates table engine where material, columns/type
families/widths, nullability/defaults, index uniqueness and ordered columns,
foreign-key target/columns/delete rule, and known checksum drift in existing
history.

Metadata cannot prove these historical effects: 012/014 data seeding/repair;
015 token backfill quality; 016 and 025 historical-row backfills; 017 reset
token secrecy; 021 business calculation correctness; 023/024/026 runtime
transaction, callback, encryption, worker, lease, or retention behavior. A
successful metadata gate therefore proves schema capability only, not that the
past DML or application behavior happened correctly. Such claims need
separate, explicitly authorized synthetic-data tests.

### Implemented baseline decision order and tests

`api/src/Core/BaselineCapabilityValidator.php` now implements the pure 026
manifest comparator, while `MigrationRunner::baseline()` invokes it before
`ensureTrackingTable()`. This is source and database-free-unit evidence only;
the PDO metadata reader has not been exercised against an engine.

1. List migration files/checksums and reject checksum drift or an unknown
   requested range.
2. Read metadata and build the observed capability model without creating a
   tracking table.
3. Compare it to the immutable manifest for the requested range; reject every
   missing/incompatible capability.
4. Inspect existing history read-only. Reject conflicting filename/checksum
   records; do not infer absent history as approval.
5. Require an explicit requested range and operator confirmation of the
   comparison report.
6. Only after steps 1-5 succeed may a separate write path create/use
   `schema_migrations` and record the approved files.

`api/tests/database-safety-unit.php` covers an exact accepted 026 metadata
fixture; missing table/column; wrong type, width, nullability/default; absent,
non-unique or wrongly ordered index; wrong foreign-key target/delete rule;
engine metadata unsupported by the manifest; unknown range; existing-history
checksum drift; and a prefix that attempts to bypass a required capability.
Every rejection must return no baseline approval and no write instruction.

## ISSUE-037 measurement safety

Measure the exact `CheckoutAbuseGuard::assertAllowed()` pending-order query,
with its guest form omitting `user_id` and its authenticated form including
that third OR arm:

```sql
SELECT COUNT(*) FROM orders
WHERE status = 'pending' AND payment_status = 'pending'
  AND inventory_released_at IS NULL
  AND (LOWER(email) = :email OR REGEXP_REPLACE(phone, '[^0-9]', '') = :phone OR user_id = :user);
```

Use synthetic no-match, case-variant email-only, digit-equivalent formatted
phone-only, authenticated-user-only, mixed-OR, and inactive-order controls.
Use a small sanity population plus an explicitly approved larger population,
varying active reservation share, selectivity, NULL email, common/rare
identities, cache condition, and concurrency. Record exact application timing
method/sample count, returned count, engine version, data distribution and
hardware context separately from estimated plan rows/cost. Collect `EXPLAIN
FORMAT=JSON` when that engine supports it; record any alternative engine plan
format verbatim and do not treat estimates as elapsed timings.

The existing indexes are idx_orders_user, idx_orders_status, idx_orders_coupon
and uq_orders_lookup_token; there is no normalized contact index in the
snapshot. No index change is authorized. Only measurements showing material
query cost may justify a separately approved review of normalized indexed
contact values, a contact-identity design, or a composite state index. Any
future design must preserve email/phone normalization, NULL-email behavior,
advisory locks, pending limits and transaction semantics.

## Current status

No database was contacted and no database operation was performed. The
database-free safety unit test exercises pure validation only. ISSUE-037 and
ISSUE-043 remain partially fixed pending isolated-engine evidence.
