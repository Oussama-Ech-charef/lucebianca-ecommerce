# 2026-10-25 — Durable notification outbox and reset-request policy (P02)

## Context

Checkout and password reset were bounded by synchronous Resend calls:

- `OrderService::placeOrder()` sent a low-stock email per affected line, then
  the customer confirmation and admin mail **after** the order committed. A
  50-line order could make up to 52 sequential HTTP requests at 15 s each.
- `AuthService::requestPasswordReset()` wrote the token and then awaited the
  reset email. An unknown address returned immediately, so provider latency
  distinguished known accounts even though the response text was generic.
- Repeated reset requests replaced a usable link and sent more mail within the
  IP rate-limit budget.

P02 replaces delivery with a transactional outbox and a CLI worker, and adds a
recipient-scoped reset cooldown. It preserves checkout, stock, payment, auth,
API response shapes and existing notification toggles.

## Decision

### Durable intent, not in-request delivery

Add `notification_outbox` (migration **026**) and enqueue rows **inside the
business transaction** that owns the change:

| Producer | Transaction | Rows |
|---|---|---|
| Checkout | The order, stock decrement, checkout idempotency completion and coupon usage already share one transaction | Customer confirmation, admin new order, one aggregated low-stock message when applicable |
| Password reset | The token hash, expiry, cooldown anchor and delivery intent share one transaction | One encrypted reset message |

Provider work happens only in `api/scripts/process-notifications.php`, outside
any database transaction. Checkout and reset responses never call Resend.

A database failure while enqueuing rolls the order/token change back. This is
deliberate: losing an accepted order's notification intent is worse than
failing the request before commit.

### Schema

`notification_outbox` stores:

- a unique `dedupe_key` (SHA-256 hex), event/aggregate identity and JSON payload;
- `pending` / `processing` / `completed` / `suppressed` / `dead` status;
- attempt count, `available_at`, optional `expires_at`;
- lease owner (`locked_by`, `locked_until`) and a short `last_error` code;
- timestamps. Queue timestamps are UTC; application reset timestamps keep their
  existing local-time convention.

`users.password_reset_issued_at` is the cooldown anchor. It is nullable so the
migration preserves existing accounts.

The migration is additive and idempotent:
`CREATE TABLE IF NOT EXISTS` plus an `INFORMATION_SCHEMA`-guarded `ALTER`.
`database/schema.sql` contains the same definitions for fresh installs.

### Deduplication and idempotency

- Outbox dedupe keys are deterministic:
  - checkout: `sha256("notification:v1:<event>:<order_id>")`;
  - reset: `sha256("notification:v1:auth.password_reset:<token_hash>")`.
- A unique index makes producer retries/replays no-ops. Checkout idempotency
  replay therefore cannot enqueue a second intended message.
- The worker sends `Idempotency-Key: lb_<dedupe_key>` on every provider attempt.
  Retries of the same row reuse the same key.
- Resend documents idempotency-key retention for **24 hours**
  (<https://resend.com/docs/dashboard/emails/idempotency-keys>, retrieved
  2026-10-25). Within that window an ambiguous retry is deduplicated
  provider-side. Beyond it, external delivery is **at-least-once**, not
  exactly-once. This is documented rather than claimed as a guarantee.
- HTTP 409 is retried because Resend documents a concurrent in-progress key as
  safely retryable. A genuine key/payload mismatch exhausts the attempt ceiling
  and becomes `idempotency_conflict` in the dead-letter set.

### Worker, scheduling and retry

`NotificationOutboxWorker`:

1. terminalizes expired pending/abandoned rows (`expired`);
2. claims due or lease-expired rows in a short transaction, incrementing
   `attempts`;
3. refreshes the claimed row's lease immediately before its provider call, then
   delivers outside any transaction;
4. records `completed`, a retry, a typed suppression, or `dead`;
5. deletes terminal rows older than the retention window.

Defaults: batch 25, up to 20 batches per run, 900 s lease, 8 provider attempts,
30-day retention. Retry backoff is deterministic exponential:
30, 60, 120, 240, 480, 960, 1920, 3600 s (capped at one hour). A retryable
failure on attempt 8 becomes `dead`. A permanent provider rejection is
dead-lettered immediately. Every terminal write clears `payload`.

Success and deliberate suppression are terminal and retain no payload. Only
short codes such as `toggle_disabled`, `recipient_missing`,
`reset_superseded`, `reset_expired`, `provider_unavailable`,
`provider_rejected` and `transport_unavailable` are stored.

The CLI entry point takes a MySQL advisory lock, so overlapping cron launches
produce one worker per database. Exit codes:

- `0` — healthy, including “another worker is already running”;
- `1` — infrastructure failure, lost lease, or newly dead-lettered messages;
- `2` — invalid configuration/arguments.

**No scheduler was installed or enabled.** Deployment must add a cron/systemd
timer separately, after authorization. Example:

```cron
* * * * * cd /srv/lucebianca && /usr/bin/php api/scripts/process-notifications.php >> /var/log/lucebianca-notifications.log 2>&1
```

The command is safe to overlap because of the advisory lock, but one run should
normally finish before the next minute starts. Tune with
`NOTIFICATION_BATCH_SIZE`, `NOTIFICATION_MAX_BATCHES`,
`NOTIFICATION_LEASE_SECONDS`, `NOTIFICATION_RETENTION_DAYS` and
`NOTIFICATION_MAX_ATTEMPTS`; CLI flags override the environment.

### Checkout notification policy

- The existing settings are rechecked at delivery:
  `notify_customer_order_confirmation`, `notify_admin_new_order`,
  `notify_admin_low_stock`.
- Enqueue records only what is enabled at commit time. A later toggle change
  is honored at delivery: disabled means `suppressed`, with no provider call.
- Customer recipient: the order snapshot email, falling back to the linked
  user's address. Missing recipient means `recipient_missing`.
- Admin recipient: `ADMIN_EMAIL`, then `store_email`, then `admin_email`.
  Missing recipient means `recipient_missing`.
- Low-stock lines in one order become **one** message. A 50-line order produces
  at most three rows, not 52 provider calls.
- Checkout events expire after 30 days. Reset events expire at the account
  token's expiry. Expired intent is never sent.

### Password-reset policy

- Public requests keep the same generic response for known and unknown
  addresses and for internal enqueue failures.
- Known accounts: one transaction locks the user row, checks the cooldown,
  writes a new token hash/expiry/anchor and enqueues encrypted intent.
- **Cooldown: 15 minutes (900 s), scoped to the recipient account.** A request
  at or inside the boundary (tested at 899 s) neither replaces the usable token
  nor enqueues mail. A request after it (tested at 901 s) issues a replacement.
- This prevents both link replacement and message amplification. It works
  alongside, not instead of, the existing IP request limit.
- At delivery the worker re-reads the account. If the hash no longer matches
  (newer request, successful reset, credential change), it records
  `reset_superseded` and does not send. If the account token or queue envelope
  expired, it records `reset_expired`.
- Tokens remain single-use and expire after one hour; the existing
  `consumePasswordReset()` conditional update still makes concurrent use
  exactly-one-winner.
- A successful reset does not clear the cooldown anchor, so immediate re-request
  cannot spam the recipient. After 15 minutes legitimate recovery resumes.

### Protecting reset secrets

- `NotificationSecretBox` encrypts the recipient, name, raw token, token hash
  and expiry with **AES-256-GCM** (12-byte nonce, 16-byte tag, versioned
  `v1.` base64url envelope, fixed AAD).
- The key is derived with HKDF-SHA256 from `JWT_SECRET`, domain-separated from
  JWT signing. A secret shorter than 32 bytes fails closed.
- Resetting `JWT_SECRET` intentionally makes queued reset envelopes
  undecryptable; they dead-letter (`payload_decrypt_failed`) instead of sending
  a stale link. Drain the queue before rotating, or accept that outcome.
- The outbox stores only `{"secret":"v1..."}` for reset events. Recipient
  address, token and message body are absent from the row. Tests assert this.
- Logs and worker output contain counts and short codes only. Exception text is
  not logged because provider bodies can echo recipients.

## Delivery guarantees and limitations

- **Producer durability:** committed intent survives process failure and is
  retried by later worker runs. Rollback leaves no sendable row.
- **Processing:** a crash after claim is recovered after the lease expires.
  Attempt count is preserved. The conditional terminal writes prevent an
  expired claimant from overwriting a newer result.
- **External delivery:** at-least-once. A timeout or 5xx is ambiguous and may
  already have been accepted. The stable provider key deduplicates within
  Resend's documented 24-hour retention. There is no exactly-once guarantee
  beyond that window, and no provider delivery receipt is stored.
- **Ordering:** not guaranteed between event types. Each message is independent.
- **Backlog:** delivery latency depends on a running scheduler. Without cron,
  rows remain `pending`; nothing is silently dropped.
- **Single-worker design:** the advisory lock serializes workers per database.
  Lease recovery still protects against crashes and operator bypass.
- **Suppression vs. delivery:** a toggle/recipient failure is terminal and is
  not retried automatically. This matches the existing “disabled means no mail”
  policy; re-enable a toggle and create new intent if a message is still needed.
- **Timing:** removing provider latency closes the dominant known/unknown
  signal. Known accounts still do a small transaction and cryptographic work;
  no claim of perfect network-timing equivalence is made. IP limits and
  deployment-level abuse controls remain necessary.
- **Retention:** terminal rows are deleted after 30 days, bounded per run.
  Dead-letter rows are counted/logged; operators should inspect them before
  cleanup.
- **Response bodies:** the current implementation does not store provider
  response bodies. This limits forensic detail but prevents PII/secrets leakage.

## Monitoring and operations

Useful read-only checks:

```sql
SELECT status, COUNT(*) FROM notification_outbox GROUP BY status;
SELECT COUNT(*) FROM notification_outbox
 WHERE status = 'pending' AND available_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE;
SELECT id, event_type, attempts, last_error, created_at, completed_at
  FROM notification_outbox WHERE status = 'dead' ORDER BY id DESC LIMIT 50;
```

Alerts should cover:

- worker exit code `1` or absent cron output;
- `pending` backlog older than a few minutes;
- any growth in `dead` (inspect logs/metadata, not recipient data);
- database/advisory-lock errors in `api/storage/logs/app-error.log`.

`process-notifications.php` intentionally prints only counts: claimed,
delivered, suppressed, retried, dead, expired and cleaned. It does not print
recipients, tokens or provider bodies.

## Rollout and rollback

Before deployment:

1. Back up the database and verify restore procedure (see
   `docs/runbooks/backup-and-restore.md`).
2. Confirm `JWT_SECRET` is at least 32 bytes and stable; back it up with the
   deployment secrets.
3. Apply migration 026 through the approved migration path (P05 gates existing-
   database rollout). Additive objects do not change existing behavior.
4. Deploy the code, run the worker once manually with a small batch
   (`--batch-size=1`) and confirm the counts/logs.
5. Only after authorization, install the cron/systemd timer. No scheduler is
   installed by this change.
6. Verify toggles and recipients in settings before enabling traffic.

Rollback:

1. Stop the scheduler to prevent new delivery.
2. Redeploy the previous application code. Old code ignores the additive table
   and column; checkout/reset revert to their previous synchronous behavior.
3. Leave migration 026 objects in place. Dropping them is destructive and
   requires explicit authorization, a backup, and confirmation that no rows are
   needed for diagnosis.
4. Pending rows may be drained by the new worker after a forward-fix; do not
   delete them merely because the code was rolled back.

## Verification evidence

- `php api/tests/run-unit-tests.php` — 299/299 passed.
- `php api/tests/run-api-tests.php` — 764/764 passed (isolated
  `lucebianca_test*`, schema snapshot 22 tables, migration 026 isolated apply).
- Coverage includes checkout no-await/no-provider, atomic rollback, 50-line
  aggregation, replay dedupe, disabled toggles, missing recipients, worker
  retry/backoff/dead-letter, ambiguous timeout, lease crash recovery, retention,
  CLI lock/exit codes, reset cooldown boundaries, supersession, expiry,
  single-use, token secrecy, concurrent reset requests and concurrent token
  consumption.

Implementation is locally verified only; no production deployment, scheduler
activation, real Resend traffic or production database migration was performed.
