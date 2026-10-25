# Audit remediation — 2026-10-24

## Scope and safety

The user authorized phased implementation of the comprehensive audit. Existing
functionality, the PHP service/repository architecture, and the storefront design
are retained. No deployment, commits, real payments, customer notifications, or
changes to the development/production database are authorized by this work.
Database verification uses unique local `lucebianca_test_*` databases only.
Existing migrations 001–021 remain frozen; new changes use additive migrations.

Workspace/project: `C:\Users\ULTRA PC\Desktop\lucebianca`.
Project agent guidance: the nested `.agent` directory and `frontend/AGENTS.md`.
Initial branch: `main`; initial working tree: clean.

## Implementation order

0. Discovery and baseline verification.
1. Google linking, debug flags, refresh/reset atomicity and credential revocation,
   verification resend protection.
2. Payment attempts, retries, cancellation, and order/inventory transition policy.
3. Checkout idempotency, authoritative quote confirmation, guest abuse controls,
   reservation expiry, and WhatsApp recipient validation.
4. Customer order navigation/history, session lifecycle, admin logout, catalog
   freshness, cart clearing, notifications, historical snapshots, catalog limits.
5. Bounded atomic caching, warning recovery, transactional settings, migration
   serialization/compatibility, backup completion, environment configuration,
   bounded polling, tab synchronization, and modal focus.
6. Demonstrated performance improvements and incremental maintainability work.
7. Final static, integration, database, browser, and regression verification.

Agents have separate ownership of security/authentication, frontend, and
database/QA/operations; the root integrates shared routes, schema, runners, and
cross-layer behavior. Each phase is reviewed and checked before dependent work.

## Confirmed decisions

- Google email matching alone is insufficient to link an existing local account.
  Linking requires a currently authenticated session for that same account. New
  Google registration and already-linked sign-in remain supported. Password reset
  remains the existing ownership-recovery path.
- Customer credential versions invalidate existing access tokens after a password
  reset without requiring a new session table. Legacy versionless tokens represent
  version zero and cease to work once the account version changes.
- The user selected **48 hours, configurable**, for pending, unconfirmed COD and
  WhatsApp reservation expiry. Processing/confirmed orders retain reservations.
- The user subsequently selected **Stripe instead of CMI**, supplied sandbox
  credentials and a webhook secret, and authorized the integration. Stripe
  hosted Checkout uses automatic capture and signed Session webhooks. CMI is
  retained as an explicit legacy adapter, not the default provider. Supplied
  credentials are stored only in the ignored local API environment.
- Checkout requires both an immediate UI submission guard and database-backed
  idempotency. Server quote changes require renewed customer confirmation.

## Baseline evidence (before implementation)

Environment: Windows PowerShell, PHP 8.5.1, Node 24.14.0, existing dependencies.

- PHP lint: 98 first-party PHP files passed `php -l` (all PHP beneath `api`,
  excluding `vendor`).
- From `frontend`: `node node_modules/typescript/bin/tsc --noEmit --incremental false`
  passed, exit 0.
- From `frontend`: `node node_modules/eslint/bin/eslint.js src --no-cache`
  passed, exit 0.
- `php api/tests/run-unit-tests.php`: 120/120 passed.
- `php api/tests/run-api-tests.php`: 341/341 passed with
  `LB_TEST_DB_HOST=127.0.0.1` and a unique `lucebianca_test_b0_*` target; that
  database was dropped by teardown. Mail/Google calls were disabled; gateway
  callbacks were simulated. No real application database was migrated or reset.

The debug regression was added first: the unit suite failed 120/121 because the
explicit configuration API was absent. After explicit flag parsing and forced
production diagnostic suppression, it passed 141/141.

## Phase checkpoints

Phase 0 complete. Phase 1 complete: 160/160 unit checks and 395/395 API checks.
The first expanded API run passed 391/395; the reset concurrency fixture used a
database-clock expiry inconsistent with the application timezone. Correcting the
fixture to production's one-hour application-clock representation resolved all
four failures. Refresh/reset concurrency and rollback were executed, not inferred.

Phase 2 complete: 174/174 unit checks and 494/494 API checks passed against a
disposable database. Frontend TypeScript, targeted ESLint, and ten redirect
validation boundaries passed. Payment attempts
are persisted before redirect; pending initiation replays reuse one reference.
New orders require registered references. Legacy version-zero orders may adopt
their first verified pre-upgrade callback; beginning a new attempt closes that
fallback. Fulfillment may move forward (including skips) only with reserved stock;
card fulfillment additionally requires confirmed payment. Paid payment state and
cancelled/delivered fulfillment states cannot be reversed through ordinary edits.

Stripe API version is pinned to `2026-09-30.endive` using the official current
versioning documentation. A real sandbox smoke check created and immediately
expired one synthetic MAD Checkout Session, with no payment. Windows PHP needed
the native trusted-CA store; TLS verification remains enabled. The provider check
also established that this API version requires `allowed_payment_method_types`.
Unit/integration tests continue to use synthetic keys and transport responses.
Actual payment completion and external webhook forwarding are separate checks.

Phase 3 complete: 205/205 unit checks, 548/548 API checks, full TypeScript and
source ESLint passed. Eight mocked browser scenarios passed 45 assertions,
including lost-response recovery, concurrent submit prevention, quote review,
purchase-specific cart consumption, historical confirmations and current
WhatsApp recipients. Both browser test servers stopped, generated tsconfig
changes restored, and disposable API database dropped. Font/visual acceptance
was not established by these semantic checks. Checkout requires an
Idempotency-Key and a reviewed authoritative quote. A repeated identical request
returns the same order and lookup token without reserving stock or notifying
again. Changed prices, shipping or a valid coupon value require renewed review.
New logical requests are limited per IP and by unconfirmed account/email/phone
reservations; defaults are configurable. Forwarded IPs are resolved from the
trusted edge. WhatsApp rejects the original placeholder and invalid recipients.
Only pending, unpaid, unreleased offline orders are eligible for the confirmed
48-hour expiry policy; processing/confirmed orders remain reserved.

The scheduler should run `php api/scripts/expire-unconfirmed-orders.php` every
15 minutes. It handles both card attempts (30 minutes by default, retaining stock
when Stripe closure cannot be verified) and unconfirmed offline orders. Runs are
serialized per database and bounded to 100 candidates per batch, ten batches by
default; `--batch-size` and `--max-batches` override those bounds. The existing
`expire-card-pending.php` command remains a card-only compatibility entry point.
Do not schedule both commands unnecessarily. No scheduler was installed here.

Phase 4 implementation begins after this checkpoint. Its scope covers account
history/detail navigation, coordinated customer refresh, explicit Google linking,
admin session revocation, catalog freshness, shipping notifications after commit,
immutable order-item identity, and catalog/variant validation. Review also
confirmed stale admin variant forms can overwrite stock reserved since loading;
metadata saves must omit unchanged stock and actual stock edits must compare the
previous quantity before replacing it.

Shipping notices are sent after the owning admin transaction commits and only
when fulfillment actually changes to processing, shipped or delivered. Repeated
or payment-only updates do not send another notice. Notification failure keeps
the committed result successful; delivery remains best-effort, without a durable
outbox guarantee. Legacy owned orders without a captured email can use their
owner's email. The notification test observer uses a second database connection
to verify that the transition is externally visible before notification.

Variant stock replacement now has a coordinated-client protocol: requests that
change `stock_quantity` must include the loaded `expected_stock_quantity`.
Missing expectations return 422; stale expectations return 409 with
`code=stock_changed` and `current_stock_quantity`, without applying accompanying
metadata. Deploy the updated admin frontend with this API change.

Migration 025 captures product ID/name/slug, SKU, size, color and the selected
image on each order line. A version sentinel preserves an intentionally NULL
image. Existing lines are backfilled once from their current known catalog
metadata; original earlier names or images cannot be reconstructed. Historical
prices remain unchanged. The backfill can scan many order lines, so choose a
maintenance window and verify a backup before applying it. Existing deletion
restrictions remain in force.

Phase 4 complete: PHP syntax passed for 125 first-party files; 205/205 unit
checks and 645/645 API checks passed against a newly created disposable
database, which was dropped by teardown. Frontend TypeScript and source ESLint
passed. Eight isolated browser checkout scenarios passed 45 assertions with
synthetic loopback API fixtures. Customer requests refresh only after a 401 and
retry once; cross-tab identity changes fail with `session_changed`, rather than
replaying under a different customer. Cookie rotation coordination requires the
browser Web Locks API for automatic refresh; unsupported browsers retain normal
valid-token operation but are asked to sign in again on expiry. No Stripe event,
mail, or production account was exercised by these checks.

Phase 5 hardening: process environment variables now override `.env` values,
so service-manager and CI secret injection work without writing secrets to the
filesystem. Admin settings batches execute in one transaction with deterministic
key order. The migration command takes a database advisory lock for mutating
runs; dry runs remain read-only. The file cache now uses bounded TTLs and entry
sizes, temporary-file publication, expiry/corruption cleanup and a maximum
entry sweep. PHP's suppressed best-effort warnings are again respected by the
global error handler. Backup creation writes to a temporary gzip file, checks
the dump exit and nonempty output, then publishes it; its disposable integration
regression validates compressed schema content and retention. A full restore
drill remains a deployment responsibility because it must run against an
operator-created disposable database and the installed MySQL client.

## Deployment and verification boundary

New migrations must be reviewed and applied after a backup, before deploying code
that consumes their columns. Tests against a fresh snapshot do not replace
upgrade-path tests. External mail, Google, Cloudinary, and CMI behavior is not
verified by simulated integration tests. Production readiness requires both the
local regression evidence and the outstanding provider/deployment checks.
