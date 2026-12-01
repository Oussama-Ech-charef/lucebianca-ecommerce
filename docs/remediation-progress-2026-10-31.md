# Technical audit remediation — 2026-10-31

## Continuation — 2026-11-01

- Database verification planning: added
  `docs/runbooks/isolated-database-verification-plan.md` for ISSUE-037 and
  ISSUE-043. It defines local isolation gates, required authorizations, exact
  checkout EXPLAIN/benchmark scenarios, and a read-only baseline capability
  contract. No database connection, migration, fixture, provider, or deployment
  action occurred; both issues remain NOT FIXED.

- Release-verification continuation: inspected `frontend/tsconfig.json` after
  the isolated Next run. No generated `.next-codex-*` paths remain; its
  remaining mixed line-ending state has no semantic Git diff and was preserved
  to avoid overwriting a possible user change. From the project root, the
  isolated `php api/tests/run-unit-tests.php` suite passed 302/302, CI YAML
  parsed, `git diff --check` passed, and the issue inventory reconciled 69
  active plus 4 archived records to all 73 original IDs. No migration,
  destructive database test, provider operation, or deployment was run.

- ISSUE-022 partial remediation: moved every cart read-modify-write path,
  including purchase consumption, to a single `lucebianca:cart:mutation` Web
  Lock. The no-Web-Locks fallback serializes same-tab writes only; cross-tab
  atomicity explicitly depends on Web Locks. Added a deterministic two-tab
  regression that holds the first mutation while a second starts. `npx tsc
  --noEmit --incremental false` and focused ESLint passed. The browser runner
  returned without captured output, so it is not recorded as a passing runtime
  assertion. ISSUE-022 remains PARTIALLY FIXED pending observable multi-tab
  execution. Status totals are now 4 FIXED, 49 PARTIALLY FIXED, 3 NOT FIXED,
  8 BLOCKED and 9 UNVERIFIED (73 total).

- ISSUE-022 browser-harness diagnosis: instrumented
  `frontend/tests/cart-storage-events.mjs` with explicit launch/navigation/
  contention/cleanup watchdogs, a Web Locks capability assertion, stage logs,
  and forced server-connection cleanup. `node tests/cart-storage-events.mjs`
  now fails visibly with `Timed out during Chromium launch after 5000ms` and
  exit code 1, before any page or lock operation. This establishes an
  environment launch blocker rather than a cart-race result; the issue remains
  PARTIALLY FIXED.

- ISSUE-068 partial remediation: extracted database-free catalog product and
  variant request-boundary validation from `ProductsController` to
  `ProductService`; controller entry points delegate without changing their
  HTTP, authorization, transaction, or persistence responsibilities. Added
  `api/tests/product-service-validation-unit.php`. `php -l` passed for the
  service, controller and test; the new test and `api/tests/input-type-unit.php`
  passed, and `git diff --check` passed. Status totals are now 4 FIXED, 50
  PARTIALLY FIXED, 2 NOT FIXED, 8 BLOCKED and 9 UNVERIFIED (73 total).

- ISSUE-036 partial remediation: changed the checkout settings path from an
  exclusive `FOR UPDATE` read to deterministic transaction-scoped `LOCK IN
  SHARE MODE` reads. The new `api/tests/settings-shared-lock-unit.php` passed,
  as did `php -l api/src/Repositories/SettingsRepository.php`, `php -l
  api/tests/settings-shared-lock-unit.php`, and the isolated full
  `php api/tests/run-unit-tests.php` suite (302/302). The focused test is now
  included in the API CI workflow. A direct `php
  api/tests/checkout-unit-regressions.php` invocation failed before execution
  because that include-only file expects its parent runner's `App\\Core\\Env`
  bootstrap; the parent suite passed. No real-database concurrency workload was
  run, so the issue remains partial pending an authorized disposable
  MySQL/MariaDB reader/writer race test. Status totals are now 4 FIXED, 44
  PARTIALLY FIXED, 8 NOT FIXED, 8 BLOCKED and 9 UNVERIFIED (73 total).

- Issues 029-031 partial remediation: image uploads now retain Cloudinary
  public IDs for best-effort compensation when a later upload or database
  persistence operation fails. Database image mutations now use one transaction
  after locking the owning product, so supported requests serialize main-image
  selection and either commit the clear/insert batch or roll it back. `php -l
  api/src/Services/CloudinaryService.php`, `php -l
  api/src/Controllers/Admin/ProductsController.php`, `php
  api/tests/image-sort-order-unit.php`, and the isolated `php
  api/tests/run-unit-tests.php` suite (302/302) passed. No provider call,
  database rollback test, or concurrent database race was run. A durable
  cleanup/reconciliation mechanism and real-database verification remain.
  Status totals are now 4 FIXED, 47 PARTIALLY FIXED, 5 NOT FIXED, 8 BLOCKED and
  9 UNVERIFIED (73 total).

- ISSUE-046 partial remediation: retained `/api/health` as liveness and added
  the separate `/api/ready` database-readiness route. It runs only `SELECT 1`,
  returns a secret-free 503 when persistence is unavailable, and excludes
  optional provider dependencies. Deployment health-check routing and real
  failure/recovery behavior remain unverified. Status totals are now 4 FIXED,
  48 PARTIALLY FIXED, 4 NOT FIXED, 8 BLOCKED and 9 UNVERIFIED (73 total).

- Group A current verification (ISSUE-001 through ISSUE-003): `php
  api/tests/run-invoice-unit-tests.php` passed 53/53 with GD enabled, and
  `php -n -d extension_dir=C:/php/ext -d extension=mbstring -d extension=curl
  api/tests/run-invoice-unit-tests.php` passed 53/53 with GD disabled. `php
  api/tests/run-notification-unit-tests.php` passed 44/44 using fake transport
  and no database. An isolated local Next server with synthetic loopback API
  responses was started for `node tests/dialog-regressions.mjs`; the command
  exited successfully, but its runner emitted no assertion summary in this
  execution, so it is recorded as an exit-status check rather than renewed
  rendered-test evidence. Invoice HTTP/visual checks, outbox database/worker
  checks, manual screen-reader checks, provider delivery, and deployment remain
  unverified; all three issues remain PARTIALLY FIXED.

- Group B review: ISSUE-043 baseline safety remains NOT FIXED. The current
  integration harness intentionally creates and drops named scratch databases,
  so it was not run. A schema-capability manifest cannot be safely inferred
  from migration filenames alone. ISSUE-037 likewise needs measured
  query-plan evidence before any index/schema change, ISSUE-022 needs a
  reproducible multi-tab mutation protocol after its prior failed experiment,
  and ISSUE-068 needs a narrowly tested application-service boundary.

- Release verification: `composer validate --no-check-publish` completed with
  Composer's existing advisory that the exact `tecnickcom/tcpdf` 6.11.4
  requirement is discouraged by its generic semver guidance. The isolated
  `php api/tests/run-unit-tests.php` suite passed 302/302, `npx tsc --noEmit
  --incremental false` and `npx eslint src --no-cache` exited successfully,
  and the API-timeout, sequential-polling, wishlist-identity, and
  invoice-download frontend regressions passed. CI YAML parsed, `git diff
  --check` passed, and the documentation inventory reconciled 69 active plus
  4 archived records to all 73 original IDs. No database migration, provider
  request, deployment, or destructive integration runner was executed.

- Fixed 069: corrected the product-page comment describing review initialization
  and the configuration header's overstated fail-closed claim; `node tests/config-regressions.mjs`
  passed from `frontend`. The issue is archived with its evidence. Status totals are now 4 FIXED,
  43 PARTIALLY FIXED, 9 NOT FIXED, 8 BLOCKED and 9 UNVERIFIED (73 total).
- Current checks: `php api/tests/run-invoice-unit-tests.php` passed 53/53;
  `php -n -d extension_dir=C:/php/ext -d extension=mbstring -d extension=curl api/tests/run-invoice-unit-tests.php`
  passed 53/53 with GD disabled; `php api/tests/run-notification-unit-tests.php`
  passed 44/44 with fake transport and no database. From `frontend`,
  `node tests/reviews-initial-regressions.mjs` passed its mocked initialization
  and continuation checks. These do not establish production operation or
  invoice HTTP/visual and outbox database integration behavior.
- Current dialog check: from `frontend`, with the isolated Next server at
  `http://127.0.0.1:33101`, `$env:LB_BROWSER_BASE_URL='http://127.0.0.1:33101'; node tests/dialog-regressions.mjs`
  passed nine rendered Chromium scenarios and 252 assertions using synthetic
  API responses. Manual screen-reader and nested-dialog checks remain open.
- Current isolated full PHP unit check (no database):
  `$taskTestRoot = Join-Path (Get-Location) ('tmp\codex-unit-' + [guid]::NewGuid().ToString('N')); New-Item -ItemType Directory -Path $taskTestRoot | Out-Null; $env:TMP=$taskTestRoot; $env:TEMP=$taskTestRoot; $env:LB_UNIT_OUTPUT_ROOT=$taskTestRoot; php api/tests/run-unit-tests.php`
  passed 302/302. Its temporary files and test reports were isolated under a
  new project `tmp` directory; no existing development reports were used.
- Issue 027 partial progress: the admin product form reports/retries failed or
  malformed category/size/color loads, and category details report/retry failed
  product loads with cancellation of stale requests. Current commands from
  `frontend`: `npx tsc --noEmit --incremental false`,
  `npx eslint 'src/app/admin/(protected)/products/product-form.tsx' 'src/app/admin/(protected)/categories/categories-client.tsx' --no-cache`,
  and `$env:LB_BROWSER_BASE_URL='http://127.0.0.1:33101'; node tests/admin-option-recovery.mjs`
  passed. The browser uses synthetic responses; authenticated CRUD/uploads and
  deployed CI remain unverified. The new browser check is referenced by CI.
- Checkout verification: from `frontend`,
  `$env:LB_BROWSER_BASE_URL='http://127.0.0.1:33101'; node tests/checkout-regressions.mjs`
  passed eight rendered scenarios and 45 assertions against synthetic API
  responses. The loopback server was stopped and its generated tsconfig changes
  were restored. Next fell back to local fonts because Google Fonts could not be
  reached; no real payment, email or database operation was performed.
- Next groups: safe P1 rendered/dialog and invoice verification; outbox
  transaction and worker evidence where a non-destructive isolated database
  harness is available; then cart concurrency and image upload atomicity.

This record tracks the current continuation separately from pre-existing work. Issue descriptions and historical evidence are in `technical-audit-issues/`; statuses below require current verification. The initial verification classified 007 and 039 fixed; 001, 002, 003, 006, 040, 041, 042, 053 and 067 partial; 047–051 and 071–073 unverified; all others not fixed. This baseline is not a claim about deployment.

## Historical independent issue re-audit reconciliation (before the continuation)

All 73 original issue records were assessed against current source and their
documented criteria. The reconciliation is: **3 FIXED, 44 PARTIALLY FIXED,
9 NOT FIXED, 8 BLOCKED, 9 UNVERIFIED, 0 NOT APPLICABLE**. Resolved IDs 013,
056 and 059 are retained in `technical-audit-issues/RESOLVED-ISSUES.md`; all
other IDs retain their individual files. Classifications do not establish
production operation, real provider behavior or full application coverage.

## Historical reconciliation before the 2026-11-01 independent re-audit

The independent re-audit's source review found that
ISSUE-069 remains PARTIALLY FIXED: the product-page review comment still
claims self-fetching and a one-hour ISR window, contrary to current code.
Therefore the earlier FIXED classification and counts below are historical,
not a fully reverified current inventory. No other status below is implied to
have been independently reconfirmed by this note.

### Re-audit evidence collected so far

- Independently reviewed and documented to date: 001–010, 012, 014–021, 023,
  025–028, 032, 034–035, 038–042, 044, 052–055, 057–058, 060, 064, 067,
  069–070 PARTIALLY FIXED; 011, 024, 033, 061–063 and 065–066 BLOCKED pending
  policy; 022, 029–031, 036–037, 043, 046 and 068 NOT FIXED; 045, 047–051
  and 071–073 UNVERIFIED; 013, 056 and 059 FIXED and archived in
  `technical-audit-issues/RESOLVED-ISSUES.md`. All 73 issue records have been
  reviewed against their acceptance criteria; unverified statuses explicitly
  indicate where runtime or external evidence is unavailable. This is not a
  claim that production or every application feature was exercised.

- Workspace: `C:\Users\ULTRA PC\Desktop\lucebianca` on Windows. Source
  and configuration contain pre-existing uncommitted changes. No application
  source was intentionally edited during the re-audit.
- Current isolated checks at the project root: `php api/tests/review-rating-unit.php`,
  `php api/tests/google-token-unit.php`, `php api/tests/input-type-unit.php`,
  `php api/tests/password-boundary-unit.php`, `php api/tests/image-sort-order-unit.php`,
  `php api/tests/coupon-atomic-unit.php`, `php api/tests/admin-update-existence-unit.php`,
  `php api/tests/review-pagination-unit.php`, and
  `php api/tests/run-notification-unit-tests.php` all exited 0. The coupon and
  review pagination checks use fake PDO; the notification check reports 44
  passed and uses fake transport. These are not database or provider evidence.
- Current isolated checks from `frontend`: `node tests/api-timeout-regressions.mjs`,
  `node tests/sequential-poll-regressions.mjs`, `node tests/wishlist-identity-regressions.mjs`,
  `node tests/invoice-download-regressions.mjs`, `node tests/storefront-data-regressions.mjs`,
  `node tests/shipping-policy-regressions.mjs`, `node tests/reviews-initial-regressions.mjs`,
  `node tests/footer-social-regressions.mjs`, `node tests/pagination-regressions.mjs`,
  and `node tests/config-regressions.mjs` all exited 0. These use synthetic or
  mocked dependencies, not real browser, HTTP, payment, or deployment evidence.
- `git check-ignore -v api/config/database.php` matches the exact rule;
  `git check-ignore -v api/.env frontend/.env.local` matches both environment
  files. `git ls-files --error-unmatch api/config/database.example.php` confirms
  the example is tracked. No secret values were read or reported.
- A Python read-only inventory of `docs/technical-audit-issues/` found all IDs
  001–073, 74 Markdown files and zero broken relative links in the folder.
  This establishes document presence, not completion of the independent review.
- Database integration, migration execution, production services and provider
  calls were not performed. No issue document has been deleted. Earlier test
  results and the counts below remain historical, not current re-audit results.

This is a resumable working inventory, not a claim that all remaining items were newly re-audited. IDs not covered by a group below retain the previous verification classification, except the explicit owner-dependent blockers. Counts total 73.

| Status | Count | Issue IDs |
|---|---:|---|
| FIXED | 8 | 003, 007, 013, 014, 039, 056, 059, 069 |
| PARTIAL | 39 | 001, 002, 004, 005, 006, 008, 009, 010, 012, 015, 016, 017, 018, 019, 020, 021, 023, 025, 026, 027, 028, 032, 034, 035, 038, 040, 041, 042, 044, 052, 053, 054, 055, 057, 058, 060, 064, 067, 070 |
| NOT FIXED | 10 | 022, 029, 030, 031, 036, 037, 043, 045, 046, 068 |
| BLOCKED | 8 | 011, 024, 033, 061, 062, 063, 065, 066 |
| UNVERIFIED | 8 | 047, 048, 049, 050, 051, 071, 072, 073 |

Blockers: review quota/duplicate policy (011), delivery destinations/rates (024), remote asset ownership and retention policy (033), measured garment values and convention (061–062), approved business/legal copy (063), and session architecture/admin lifetime policy (065–066) require owner decisions or facts. Deployment-specific issues, payment-provider semantics, database integration, and worker scheduling remain unverified or conditional; the detailed group notes state their respective limitations.

## Working sequence

Groups follow related implementation and verification dependencies; priorities within each group remain applicable. Individual issue scope will be checked against the documents before changes.

1. Invoice rendering and layout: 001, 039, 040, 067.
2. Transactional notifications and recovery: 002, 006, 007; migration 026 and OpenSSL dependency.
3. Dialog and form accessibility: 003, 059 and 071 where applicable.
4. CI and test evidence: 054, 053 and confirmed workflow regression.
5. Authentication and API validation: 004, 005, 008–010, 015, 016, 019.
6. Review pagination and policies: 011, 012, 057.
7. Payment polling: 017, 018, plus conditional provider issues as applicable.
8. Customer state and cart concurrency: 020–022.
9. Shipping and pricing: 023–026, 034.
10. Frontend configuration and catalog performance: 027, 028, 055, 056, 058.
11. Catalog assets and consistency: 029–033, 035.
12. Checkout, cache and readiness performance: 036–038, 046.
13. Repository and database documentation/migration safety: 013, 014, 041–045.
14. Deployment and provider verification: 047–051, 072, 073.
15. Dependency pinning: 052. Separate newsletter/contact budgets: 060. Sizing and editorial policy: 061–064. Session architecture: 065–066. Focused architecture, comments and administrative API correctness: 067–070.

## Group 1 — invoice rendering (reviewed; integration evidence incomplete)

- Initial statuses: 001 partial, 039 fixed, 040 partial, 067 partial.
- Existing implementation and tests were present before this continuation. A previous API report records seven owner-invoice text assertion failures, so those failures need investigation before 001 can be confirmed fixed.
- The API integration runner creates and drops its test database; it is not being run under the user's prohibition on destructive database operations.
- Changes: corrected the test-only PDF inspector so a compressed stream's final CR byte is not mistaken for part of an LF delimiter; added explicit LF/CRLF regression fixtures and a database-free invoice test runner. This reproduces one concrete mechanism that can cause all text on a page to disappear from the inspector; the historical HTTP failure cannot be conclusively attributed without its original PDF or a safe integration rerun.
- Files: `api/tests/invoice-pdf-inspector.php`, `api/tests/invoice-unit-regressions.php`, `api/tests/run-invoice-unit-tests.php`.
- Tests: the new fixture failed on LF before the correction and passes afterward; `php api/tests/run-invoice-unit-tests.php` passed 53/53, and all three modified PHP files passed syntax checks. Earlier unchanged suite passed 20 repeated runs (50/50 each). No database operations were executed.
- Final statuses: 001 PARTIAL (HTTP integration and current visual checks not reverified), 039 FIXED (prepared logo and historical timing/visual evidence preserved), 040 PARTIAL (automated grapheme/width checks pass; current visual/HTTP checks remain), 067 PARTIAL (invoice extraction exists; broader coupling remains). Production state unverified.
- Follow-up 2026-11-01: a repeated full unit run failed 301/302 because PHP 8.5.12 had GD enabled and TCPDF's existing resize flag changed the prepared 256×189 logo to 225×150. Changed `InvoicePdfRenderer` to disable the redundant resize; 53/53 invoice checks then passed with GD enabled and with GD disabled (PHP `-n` plus mbstring/curl), and the full isolated unit suite passed 302/302. The first GD-disabled attempt omitted the required curl extension and failed before rendering; adding the existing required extension resolved the test setup. Current visual and HTTP verification remain pending.

## Group 2 — notification outbox and account recovery (reviewed; deployment blocked)

- Initial statuses: 002 and 006 partial, 007 fixed. The prior implementation deliberately rolls back checkout when durable enqueue fails; migration 026 and scheduler installation remain deployment dependencies.
- Changes: declared `ext-openssl` in Composer requirements and lock platform metadata, retaining all locked package versions; added an isolated no-database notification unit entry point.
- Files: `api/composer.json`, `api/composer.lock`, `api/tests/run-notification-unit-tests.php`.
- Tests: 44/44 notification cipher, fake transport and retry assertions passed; PHP syntax passed. Composer validation and platform checks passed, with existing version-constraint warnings. An offline `composer update --lock` could not access Packagist; lock metadata was updated using Composer's own content-hash function, and `composer validate` confirmed consistency. No dependencies were installed.
- Final statuses: 002 PARTIAL, 006 PARTIAL, 007 FIXED as previously verified. Database integration was not repeated because its harness drops databases. Migration 026, worker scheduling, provider integration and deployment verification require separately authorized operational work; absent the schema, notification enqueue fails closed rather than dropping durable intent. No migration, scheduler, provider or production operation was performed.

## Group 3 — modal accessibility (completed at tested scope)

- Initial status: 003 PARTIAL. The existing hook and synthetic browser suite predate this continuation; current rendered verification is pending.
- Changes: no dialog source changes needed in this continuation. The isolated Next server's generated tsconfig additions were removed after the run and the original tracked file was restored; generated output remains isolated in an ignored `.next-codex-audit-remediation` directory.
- Tests: rendered Chromium regression suite passed 9 scenarios and 252 assertions against synthetic loopback API responses; TypeScript and ESLint passed. Initial port 3010 was occupied, so the new server used 33101. Google font fetching failed and fallback fonts were used.
- Final status: 003 FIXED for the documented keyboard, role/name and background-isolation acceptance criteria. This is not a full accessibility audit or manual screen-reader verification. 059 and 071 belong to later independent accessibility review.

## Group 4 — CI and advisory evidence (partial)

- Initial statuses: 054 NOT FIXED, 053 PARTIAL. The existing untracked workflow had root-level npm commands despite the frontend lockfile being nested, invalid jobs, PHP embedded in PowerShell, and a server start that waited indefinitely.
- Changes: replaced the broken workflow with Windows PHP-unit and frontend jobs using the correct directories and lockfiles, explicit PHP setup, actual standalone browser scripts, bounded server readiness and failure propagation. The workflow does not invoke the database-dropping integration harness under this task's database restriction.
- File: `.github/workflows/ci.yml`.
- Tests: existing `js-yaml` parsed the workflow and confirmed triggers/jobs; referenced files exist; local TypeScript, ESLint, and dialog browser tests passed in Group 3. The GitHub-hosted workflow, checkout browser suite and full unit runner have not been executed in this continuation. YAML parsing alone does not validate GitHub Actions semantics.
- Final statuses: 054 PARTIAL (remote execution, isolated integration coverage and required branch checks remain unverified); 053 PARTIAL (prior advisory evidence remains point-in-time; no new registry scan or triage). No CI was triggered and no database operation was performed.

## Group 13a — credentials ignore and configuration guidance (completed)

- Initial statuses: 013 and 014 NOT FIXED. Git confirmed the intended credentials path was not ignored; Database uses `Env`, and the example incorrectly suggested a PHP file that is never loaded.
- Changes: corrected the single ignore pattern without disturbing pre-existing entries; clarified the illustrative configuration file and README to use process environment or `api/.env`, with process variables taking precedence.
- Files: `.gitignore`, `api/config/database.example.php`, `README.md`.
- Tests: `git check-ignore --no-index` confirms the intended legacy credentials path and `.env` are ignored while the example is not; PHP syntax passed; the guidance was compared with `Database::connection()` and `Env::get()`. No credentials were accessed or changed.
- Final statuses: 013 FIXED, 014 FIXED for the documented configuration mismatch. Existing tracked secrets and repository history were not assessed.

## Group 5a — Google admission and review rating (partial)

- Initial statuses: 005 and 010 NOT FIXED. Google requests had no route budget or local token shape bound; review numeric validation truncated fractions.
- Changes: gave Google login a separate per-IP budget matching the existing login budget, rejected non-string tokens at the controller and malformed/oversized compact JWTs before provider transport, leaving provider and claim verification intact. Review ratings now accept integers or canonical integer strings from 1–5 and reject fractions and other types; added pure boundary tests and future API regressions verifying no invalid review is inserted.
- Files: `api/routes.php`, `api/src/Controllers/AuthController.php`, `api/src/Services/GoogleOAuthService.php`, `api/src/Core/Validator.php`, `api/src/Controllers/ReviewController.php`, `api/tests/google-token-unit.php`, `api/tests/review-rating-unit.php`, `api/tests/run-api-tests.php`, `.github/workflows/ci.yml`.
- Tests: six malformed Google token cases rejected locally; 17 review-rating boundary cases passed; changed PHP files passed syntax; workflow YAML parsed. New API tests were added but not run because the integration harness drops databases. Valid Google provider login and rate-limit exhaustion were not exercised.
- Final statuses: 005 PARTIAL (route/provider integration and distributed limiter unverified), 010 PARTIAL (HTTP/database acceptance not rerun). The JWT length guard is a local defensive limit, not a replacement for identity verification.

## Group 15a — independent contact/newsletter rate budgets (partial)

- Initial status: 060 NOT FIXED. Both routes shared one contact bucket.
- Changes: separate newsletter key and limiter retain the existing 3-per-600-second per-action limit and middleware ordering; updated stale integration-harness comments and added a disposable local bucket test.
- Files: `api/routes.php`, `api/tests/run-api-tests.php`, `api/tests/rate-limit-buckets-unit.php`, `.github/workflows/ci.yml`.
- Tests: both isolated file buckets independently allow three attempts, reject the fourth and expose retry time; PHP syntax passed. HTTP route and CSRF behavior were not rerun because the integration runner drops databases.
- Final status: 060 PARTIAL until route-level regression verification; the rate limiter remains local to each replica (049).

## Group 10a — storefront catalog requests (completed at code-test scope)

- Initial statuses: 055 and 056 NOT FIXED. The query omitted the declared `per_page` and independent homepage calls were awaited serially.
- Changes: serialize `per_page` alongside existing filters and launch both homepage requests together with independent fallback on failure.
- Files: `frontend/src/lib/storefront.ts`, `frontend/src/app/page.tsx`, `frontend/tests/storefront-data-regressions.mjs`, `.github/workflows/ci.yml`.
- Tests: Node regression executed the actual transpiled modules, covering encoded filters, absent/empty page size, simultaneous request start and either endpoint failing while the other section remains; TypeScript and ESLint passed. Backend page-size limits remain authoritative.
- Final statuses: 055 PARTIAL (query contract passes; header-search HTTP behavior has not been exercised), 056 FIXED at controlled execution level. Actual deployed HTTP timing was not measured in this continuation.

## Group 3b — shipping settings labels (completed at tested scope)

- Initial status: 059 NOT FIXED. Both shipping labels were visually adjacent but unassociated with their inputs.
- Changes: assigned unique input IDs and matching label targets; linked the existing threshold hint with `aria-describedby`.
- Files: `frontend/src/app/admin/(protected)/settings/settings-client.tsx`, `frontend/tests/shipping-label-regressions.mjs`, `.github/workflows/ci.yml`.
- Tests: Chromium rendered the actual component with synthetic loaded state; both accessible names, unique IDs, label-click focus and threshold hint linkage passed. TypeScript, targeted ESLint and the Impeccable detector passed. This does not claim complete screen-reader or WCAG conformance.
- Final status: 059 FIXED for the documented field-label criteria.

## Group 10b — frontend configuration (partial)

- Initial statuses: 027 and 028 NOT FIXED. Several admin loaders interpolated the environment directly; the production warning helper was not invoked.
- Changes: those loaders and product upload share `API_URL`; the root server layout invokes once-per-process production diagnostics, with generic messages for invalid/local/non-HTTPS URL configuration. The warning remains non-blocking, consistent with the existing helper; it does not establish an approved release policy.
- Files: `frontend/src/app/admin/(protected)/products/product-form.tsx`, `frontend/src/app/admin/(protected)/products/products-client.tsx`, `frontend/src/app/admin/(protected)/categories/categories-client.tsx`, `frontend/src/app/layout.tsx`, `frontend/src/lib/config.ts`, `frontend/tests/config-regressions.mjs`, `.github/workflows/ci.yml`.
- Tests: configuration tests covered development fallback, production diagnostics, malformed/local/credential-bearing URLs and one-time warning; source search found no remaining direct API environment interpolation outside config; TypeScript and ESLint passed. Admin error/retry paths, actual production initialization and build/release gating were not exercised.
- Final statuses: 027 PARTIAL (visible/recoverable option-load errors remain), 028 PARTIAL (diagnostics execute in code; pre-release gate and deployment decision remain).

## Group 9a — sale pricing consistency (partial)

- Initial statuses: 025 and 026 NOT FIXED. Metadata ignored sales for products with variants; the wishlist query omitted sale price.
- Changes: extracted the existing backend sale rule (positive sale below base overrides variants); use it for product metadata, structured-data range, selector/cart price and wishlist display. The wishlist repository now returns `sale_price` without persisting wishlist price snapshots.
- Files: `frontend/src/lib/pricing.ts`, `frontend/src/app/product/[slug]/page.tsx`, `frontend/src/app/product/[slug]/variant-selector.tsx`, `frontend/src/app/wishlist/wishlist-view.tsx`, `frontend/src/lib/types.ts`, `api/src/Repositories/WishlistRepository.php`, `frontend/tests/storefront-data-regressions.mjs`.
- Tests: controlled Node tests covered valid/invalid sales, variant overrides and empty variants; TypeScript, ESLint, PHP syntax and Impeccable detector passed. The no-database tests did not execute the wishlist SQL or compare a real checkout quote/rendered metadata.
- Final statuses: 025 PARTIAL, 026 PARTIAL pending HTTP/database and rendered consistency checks; non-sale variant wishlist prices retain the existing product-level base-price behavior and require a policy decision if a variant-aware summary is desired.

## Group 11a — category cache invalidation (partial)

- Initial status: 035 NOT FIXED. Product listing cache keys depend on category names and slugs, but category writes did not invalidate them.
- Changes: successful nonempty category updates and deletes attempt the same local cache clear used by product mutations, without turning a committed category change into a failed response if cache setup throws. Added future integration assertions for warmed old/new filters across rename and delete.
- Files: `api/src/Controllers/Admin/CategoriesController.php`, `api/tests/run-api-tests.php`.
- Tests: PHP syntax passed. Database-backed integration assertions were not executed under the database restriction.
- Final status: 035 PARTIAL. A concurrent in-flight cache fill can repopulate stale data after a clear, and separate replica caches remain outside this local invalidation (050); both require a stronger coherence design and verification.

## Group 5b — request value types (partial)

- Initial status: 008 NOT FIXED. Reported registration, contact, review and category fields were coerced before type validation; newsletter subscribe had the same pattern.
- Changes: added a reusable nullable-string rule and applied it before the reported casts (and newsletter email), preserving required-field handling and ignoring supplied contact identity for authenticated customers. Google token type was handled in Group 5a.
- Files: `api/src/Core/Validator.php`, `api/src/Controllers/AuthController.php`, `api/src/Controllers/ContactController.php`, `api/src/Controllers/ReviewController.php`, `api/src/Controllers/Admin/CategoriesController.php`, `api/src/Controllers/NewsletterController.php`, `api/tests/input-type-unit.php`, `.github/workflows/ci.yml`.
- Tests: 11 string/null/non-string boundary cases passed; related Google, rating and rate-bucket tests and PHP syntax passed. No database-backed HTTP test ran.
- Final status: 008 PARTIAL: focused source paths and rule are covered, but full malformed-payload HTTP behavior and other direct-cast paths require verification. Storage bounds (009) remain independent.

## Group 5c — bcrypt input boundary (partial)

- Initial status: 004 NOT FIXED. Bcrypt cannot distinguish suffixes after 72 input bytes, and creation/reset paths accepted longer values.
- Changes: reject new customer registration/reset, admin create/change and bootstrap admin passwords over 72 bytes with explicit byte-based feedback. Existing login verification was intentionally not length-restricted to preserve access for accounts created under the old policy.
- Files: `api/src/Core/Validator.php`, `api/src/Services/AuthService.php`, `api/src/Controllers/Admin/AccountsController.php`, `api/scripts/create-admin.php`, `api/tests/password-boundary-unit.php`, `.github/workflows/ci.yml`.
- Tests: ASCII and multibyte 71/72/73-byte boundaries and a legacy bcrypt verification probe passed; PHP syntax passed. No account or database was changed.
- Final status: 004 PARTIAL: new passwords are bounded, but legacy bcrypt hashes cannot reveal whether an original password exceeded 72 bytes; compatible login therefore retains the old ambiguity until an owner-approved account migration/reset policy is designed and tested. Full API/admin integration was not run.

## Group 5d — storage-aligned input bounds (partial)

- Initial status: 009 NOT FIXED. Reviewed schema capacities are users/contact names 100 characters, emails 150, phone 20, category name 100 and slug 120, and TEXT payloads 65,535 bytes.
- Changes: added character- and byte-aware validator rules; applied them to registration, contact, newsletter subscription, review comments and category inputs, including post-normalization slug and generated suffix bounds.
- Files: `api/src/Core/Validator.php`, `api/src/Services/AuthService.php`, `api/src/Controllers/ContactController.php`, `api/src/Controllers/NewsletterController.php`, `api/src/Controllers/ReviewController.php`, `api/src/Controllers/Admin/CategoriesController.php`, `api/tests/input-type-unit.php`.
- Tests: 15 type/length cases, including multibyte character and TEXT byte boundaries, passed; related password, Google, rating and rate-limit checks and PHP syntax passed. No database writes or API harness run.
- Final status: 009 PARTIAL pending HTTP/database boundary and SQL-mode tests, including generated-slug collision behavior.

## Group 7 — payment polling lifecycle (partial)

- Initial statuses: 017 and 018 NOT FIXED. Async fixed intervals could overlap and the attempt limit was checked only after successful responses.
- Changes: replaced the fixed interval with completion-based, capped polling; added transport abort propagation and stale-result suppression; stopped on terminal/auth/not-found states; exposed a manual status check when attempts are exhausted. Initial status requests are aborted on cleanup. A stopped poll never declares payment failed without server evidence.
- Files: `frontend/src/lib/sequential-poll.ts`, `frontend/src/lib/api.ts`, `frontend/src/lib/storefront.ts`, `frontend/src/app/payment/[id]/payment-view.tsx`, `frontend/tests/sequential-poll-regressions.mjs`, `.github/workflows/ci.yml`.
- Tests: deterministic slow-request, stop/abort, late-result, repeated-error exhaustion and terminal-result cases passed; TypeScript, ESLint, workflow YAML parsing and Impeccable detector passed. No payment provider or database was contacted.
- Final statuses: 017 PARTIAL until rendered route/identity-change regression; 018 PARTIAL because a never-settling individual request has no deadline yet (019), Retry-After is not honored, and rendered error/retry states are not yet verified.

## Group 5e — shared request deadline (partial)

- Initial status: 019 NOT FIXED. Shared JSON requests had no deadline or caller cancellation, and a stalled checkout validation could retain the submit guard indefinitely.
- Changes: shared requests default to a 30-second deadline including response parsing, allow a positive override and caller abort, release timers/listeners, and expose `ApiTimeoutError` as a transport error rather than an HTTP rejection. The checkout's existing ambiguous-outcome branch therefore retains the persisted idempotency key after a timed-out order request.
- Files: `frontend/src/lib/api.ts`, `frontend/tests/api-timeout-regressions.mjs`, `.github/workflows/ci.yml` (plus the signal propagation recorded in Group 7).
- Tests: mocked request/header/body stalls, caller cancellation, invalid duration and success passed; TypeScript and ESLint passed. The synthetic Chromium checkout suite passed 8 scenarios/45 assertions, including committed order plus dropped response, reload and replay of the same key. The initial timeout unit test failed due to an ES3 test-transpile target and passed after aligning the test target with modern project JavaScript. Next's temporary tsconfig additions were restored afterward.
- Final status: 019 PARTIAL: a real checkout deadline-expiry replay, navigation cancellation across all callers, and binary download use remain unverified. Payment polls now have bounded individual JSON requests, but 018 still needs Retry-After and rendered error-state verification. No provider or database was contacted.

## Group 8a — wishlist identity isolation (partial)

- Initial status: 020 NOT FIXED. Wishlist state survived account switches; an action awaiting a CSRF token could otherwise reach the shared request helper after a different account became current.
- Changes: wishlist list and product toggle are keyed by customer ID and session generation, discarding prior component state immediately on identity changes. Async completions and session-clearing paths check the initiating identity. Wishlist API operations bind identity before fetching CSRF and recheck before mutation, while permitting same-user token renewal.
- Files: `frontend/src/app/wishlist/wishlist-view.tsx`, `frontend/src/app/product/[slug]/wishlist-button.tsx`, `frontend/src/lib/wishlist.ts`, `frontend/tests/wishlist-identity-regressions.mjs`, `.github/workflows/ci.yml`.
- Tests: controlled identity-switch/logout races during CSRF acquisition did not issue mutations; same-owner renewal remained functional. TypeScript, ESLint and Impeccable detector passed. A rendered two-tab account-switch/late-response test has not run.
- Final status: 020 PARTIAL until rendered cross-tab and failure-state verification; no real customer account was used.

## Group 8b — cart storage notifications (partial)

- Initial status: 021 NOT FIXED; 022 NOT FIXED. Cart snapshots did not subscribe to storage events and mutations are not all coordinated.
- Changes: the cart store subscribes once to relevant localStorage events, reloads a stable snapshot and notifies only when visible items change; it also refreshes when subscriptions resume and detaches the listener when unused. Corrupt storage retains the current in-memory cart.
- Files: `frontend/src/lib/cart-context.tsx`, `frontend/tests/cart-storage-events.mjs`, `.github/workflows/ci.yml`.
- Tests: actual cart store code in two Chromium tabs passed add, quantity, malformed storage, removal and unsubscribe checks; TypeScript and ESLint passed. The test used synthetic loopback HTML, not a production account or backend.
- Final statuses: 021 PARTIAL until rendered purchase/clear and hydration scenarios are exercised; 022 NOT FIXED. Visibility does not make concurrent read-modify-write operations atomic, and changing synchronous cart APIs requires a coordinated design and checkout regression tests.

## Group 5f — local same-site configuration (partial)

- Initial status: 015 NOT FIXED. The example storefront used localhost while the API URL used 127.0.0.1, which are different sites for SameSite cookies.
- Changes: aligned the example and fallback API URL with localhost, matching the existing storefront example and CORS origin; clarified the API runner's advertised address. Existing private environment files were not changed.
- Files: `frontend/.env.example`, `frontend/src/lib/config.ts`, `frontend/src/lib/api.ts`, `run-api.ps1`, `frontend/tests/config-regressions.mjs`, `frontend/tests/same-site-cookie-regressions.mjs`, `.github/workflows/ci.yml`.
- Tests: synthetic Chromium loopback servers confirmed a SameSite=Lax HttpOnly cookie is sent on a same-site cross-origin credentialed fetch; Node localhost-to-IPv4 listener probe, configuration test and TypeScript passed. No real account or backend database was accessed.
- Final status: 015 PARTIAL until actual customer login/renewal and the operator's existing local environment values are verified. Production topology remains unverified.

## Group 5g — authenticated invoice downloads (partial)

- Initial status: 016 NOT FIXED. Raw PDF fetch bypassed customer-session renewal; the invoice endpoint deliberately masks failed authorization as 404.
- Changes: owned downloads first use the existing coordinated customer `/api/account` request, then obtain the current bearer for the same identity and fetch binary PDF bytes with a deadline and post-body identity check. Guest lookup-token downloads do not require a customer session and retain their existing 404 behavior.
- Files: `frontend/src/lib/invoice-download.ts`, `frontend/src/components/invoice-download-button.tsx`, `frontend/tests/invoice-download-regressions.mjs`, `.github/workflows/ci.yml`.
- Tests: mocked expired-to-renewed bearer, failed renewal, account switch during blob read, guest token encoding and 404 behavior passed; TypeScript and ESLint passed. One initial test setup failed to wait for the asynchronous body; after explicitly waiting for the body to be in flight, the identity-switch check passed.
- Final status: 016 PARTIAL until real browser refresh-cookie, binary download/filename cleanup, and owner/guest HTTP authorization are exercised against a safely provisioned API. This change does not infer 401 from an invoice 404.

## Group 9b — shipping presentation (partial; destination policy blocked)

- Initial statuses: 023 and 024 NOT FIXED. Public shipping displayed static region fees and delivery promises that did not reflect the checkout's single flat rate and configurable threshold.
- Changes: shipping page reads uncached public settings, displays only valid configured rates and the checkout's inclusive merchandise-subtotal threshold, and falls back to a clear unavailable state. Removed unverified region prices, international tracking claims and delivery estimates; directs customers to contact the store for availability/timing. Admin threshold hint now reflects the inclusive, pre-discount calculation.
- Files: `frontend/src/app/shipping/page.tsx`, `frontend/src/app/admin/(protected)/settings/settings-client.tsx`, `frontend/tests/shipping-policy-regressions.mjs`, `frontend/tests/shipping-label-regressions.mjs`, `.github/workflows/ci.yml`.
- Tests: controlled settings, disabled threshold, malformed settings and service outage cases passed; TypeScript, ESLint, the updated Chromium label test and Impeccable detector passed. No shipping policy values were invented.
- Final statuses: 023 PARTIAL pending comparison against a safely provisioned API/quote and rendered end-to-end test; 024 BLOCKED on owner confirmation of supported destinations, timing and any regional rate policy. Removal of unsupported claims does not establish those facts.

## Group 6a — review initialization and stale comments (partial)

- Initial statuses: 057 and 069 NOT FIXED; 012 remains NOT FIXED. Review initialization fetched the entire product again after a no-store server fetch; comments incorrectly described an ISR-cached product shell and unused shipping placeholders.
- Changes: pass server-fetched reviews and average into the review component, removing its duplicate detail request while retaining moderated-submission behavior and fresh data on the next dynamic page request. Corrected the reported review/shipping comment contradictions and the now-independent newsletter limiter comment.
- Files: `frontend/src/app/product/[slug]/reviews.tsx`, `frontend/src/app/product/[slug]/page.tsx`, `frontend/src/lib/config.ts`, `frontend/src/lib/storefront.ts`, `frontend/tests/reviews-initial-regressions.mjs`, `.github/workflows/ci.yml`.
- Tests: controlled component execution rendered supplied and empty reviews without client requests; TypeScript and ESLint passed; search found none of the obsolete reported ISR/banner statements. Actual rendered request tracing and moderation integration remain untested.
- At this group's completion: 057 PARTIAL; 069 FIXED; 012 still NOT FIXED. Group 6b below records subsequent pagination work.

## Group 6b — bounded review retrieval (partial)

- Initial status: 012 NOT FIXED. Product detail embedded every approved review; subsequent client fetch duplicated that full payload (057).
- Changes: product detail now returns at most ten approved reviews plus total and an opaque continuation cursor. The public review endpoint returns bounded subsequent pages using descending creation time and ID as a stable tie-breaker; the review UI offers a guarded “Load more reviews” action and keeps moderation/submission behavior. A missing metadata field remains compatible with an older API response.
- Files: `api/src/Repositories/ReviewRepository.php`, `api/src/Services/ReviewCursor.php`, `api/src/Controllers/ProductController.php`, `api/src/Controllers/ReviewController.php`, `api/routes.php`, `frontend/src/lib/types.ts`, `frontend/src/app/product/[slug]/page.tsx`, `frontend/src/app/product/[slug]/reviews.tsx`, `api/tests/review-pagination-unit.php`, `frontend/tests/reviews-initial-regressions.mjs`, `.github/workflows/ci.yml`.
- Tests: fake-PDO checks covered bounded query size, ordering/tie-breaker and cursor validation; component checks covered initial data without a duplicate request and one continuation; PHP syntax, TypeScript, ESLint and Impeccable detector passed. No database or provider was contacted.
- Final status: 012 PARTIAL until actual SQL pagination over empty/large/concurrently moderated datasets, API compatibility and rendered navigation are tested. 057 remains PARTIAL until rendered request tracing/freshness checks.

## Group 13b — schema and migration guidance (partial)

- Initial statuses: 041 and 042 PARTIAL; 043 and 044 NOT FIXED. Documentation mixed obsolete table counts with current 026 data and reversed migration 013 engine support.
- Changes: reconciled README, test guide and backup runbook with the 22-table repository snapshot and migrations through 026; distinguished repository snapshot from deployed state, documented current Composer/browser-test requirements, added newer restore-verification objects, and corrected the migration guide's engine warning while preserving historical SQL/checksums. Explicitly cautioned that baseline recording is not proof of migration effects.
- Files: `README.md`, `api/tests/README.md`, `docs/runbooks/backup-and-restore.md`, `database/migrations/README.md`.
- Tests: counted the 22 `CREATE TABLE` declarations and listed migrations 001–026; checked new object names and searched for the corrected outdated counts/engine claim; `git diff --check` passed. No migrations, database queries or restore operations ran.
- Final statuses: 041 PARTIAL (further runbook/setup cross-check and practical restore remain), 042 PARTIAL (supported snapshot path is documented but not rerun), 043 NOT FIXED (baseline validation remains absent), 044 PARTIAL (guidance corrected; historical header intentionally immutable and engine-specific upgrade verification remains).

## Group 4b — isolated PHP unit execution (completed)

- Initial status: full current unit suite had not been repeated because its default log and latest-report paths can overlap an active development environment.
- Changes: added optional `LB_UNIT_OUTPUT_ROOT` to the existing unit runner for isolated logs and reports, retaining the normal default behavior; documented the option.
- Files: `api/tests/run-unit-tests.php`, `api/tests/README.md`.
- Tests: with a fresh project `tmp` directory configured for outputs and PHP temp files, `php api/tests/run-unit-tests.php` passed 302/302. The suite did not use a database or provider. Original development logs and reports were not overwritten.
- CI status: 054 remains PARTIAL until an actual hosted run and safe database integration coverage are verified.

## Group 15b — unavailable social links (partial)

- Initial status: 064 NOT FIXED. The footer exposed `#` placeholder links as functional social destinations.
- Changes: hide the social navigation when no valid non-local HTTPS URLs are configured; configured links retain accessible labels and safe external-link attributes. No account URLs were guessed.
- Files: `frontend/src/components/footer.tsx`, `frontend/tests/footer-social-regressions.mjs`, `.github/workflows/ci.yml`.
- Tests: controlled footer rendering omitted placeholders and preserved a synthetic configured link's label, destination and `rel`; configuration URL tests, TypeScript, ESLint and Impeccable detector passed. Owner approval of any future real account destination and rendered keyboard activation remain unverified.
- Final status: 064 PARTIAL pending rendered verification and owner-provided destinations, although placeholder links are no longer rendered.

## Group 10c — bounded shop pagination (partial)

- Initial status: 058 NOT FIXED. The shop generated one link per catalog page.
- Changes: show first/last pages and a bounded window around the current page, filling single-page gaps and marking larger gaps; retain previous/next and filter-preserving URL generation, label numbered links and allow wrapping.
- Files: `frontend/src/lib/pagination.ts`, `frontend/src/app/shop/page.tsx`, `frontend/tests/pagination-regressions.mjs`, `.github/workflows/ci.yml`.
- Tests: zero/one, small, first/middle/last and million-page window cases passed with at most seven items; existing query tests cover filter serialization; TypeScript, ESLint and Impeccable detector passed. Narrow-viewport and keyboard navigation have not been rendered.
- Final status: 058 PARTIAL pending rendered mobile and navigation verification.

## Group 15c — Cloudinary version constraint (partial)

- Initial status: 052 NOT FIXED. The manifest allowed arbitrary direct Cloudinary major versions although the lockfile fixed 3.1.3.
- Changes: constrain the existing dependency to `~3.1.3`, limiting updates to the 3.1 patch series; preserve all locked package versions and update Composer's content hash.
- Files: `api/composer.json`, `api/composer.lock`.
- Tests: Composer validation and installed platform requirements passed; no package was installed or upgraded. Upload/delete SDK integration and provider failure behavior were not exercised.
- Final status: 052 PARTIAL until focused provider-integration tests are available; the version bound is a conservative maintenance constraint, not a security-advisory finding.

## Group 11b — image sort-order validation (partial)

- Initial status: 032 NOT FIXED. Multipart sort values were coerced after uploads without enforcing unsigned SMALLINT bounds.
- Changes: resolve supplied and default sort positions before provider uploads, rejecting non-arrays, fractions, booleans, negative values and values/defaults above 65,535; preserve the post-upload image-count read for main-image selection.
- Files: `api/src/Services/ImageSortOrder.php`, `api/src/Controllers/Admin/ProductsController.php`, `api/tests/image-sort-order-unit.php`, `.github/workflows/ci.yml`.
- Tests: valid endpoints, default ordering, malformed types, fractions, negatives, overflow and default overflow passed; PHP syntax passed. No Cloudinary or database operation ran.
- Final status: 032 PARTIAL until multipart HTTP/provider-spy integration and concurrent catalog behavior are verified. 029–031 and 033 remain unresolved; this validation does not claim remote cleanup or atomic writes.

## Group 9c — concurrent coupon updates (partial)

- Initial status: 034 NOT FIXED. Separate patches could validate against stale type/value pairs and persist an invalid combined percentage.
- Changes: coupon updates now join or own a transaction, lock and re-read the current coupon, validate the complete merged discount pair, then write and commit; failures roll back owned transactions. Existing checkout discount caps remain intact.
- Files: `api/src/Repositories/CouponRepository.php`, `api/src/Services/CouponDiscount.php`, `api/tests/coupon-atomic-unit.php`, `.github/workflows/ci.yml`.
- Tests: fake-PDO test verified a stale value-only edit is rejected under a `FOR UPDATE` read without writes, rollback occurs, and a valid edit commits; PHP syntax passed. No database was contacted.
- Final status: 034 PARTIAL pending real concurrent database transactions, lock-order/deadlock coverage and checkout snapshot regressions.

## Group 15d — truthful administrative updates (partial)

- Initial status: 070 NOT FIXED. Review moderation and message-read endpoints returned success even when no row existed.
- Changes: repository updates distinguish changed rows, already-matching rows and missing rows; controllers return 404 for missing resources while retaining idempotent success for unchanged existing rows.
- Files: `api/src/Repositories/ReviewRepository.php`, `api/src/Repositories/ContactMessageRepository.php`, `api/src/Controllers/Admin/ReviewsController.php`, `api/src/Controllers/Admin/MessagesController.php`, `api/tests/admin-update-existence-unit.php`, `.github/workflows/ci.yml`.
- Tests: fake-PDO changed/no-op/missing cases passed for both repositories and PHP syntax passed. No real database or HTTP operation ran.
- Final status: 070 PARTIAL pending actual SQL row-count behavior, concurrent-delete and authenticated API/client regression verification.

## Group 8c — cross-tab cart mutation investigation (not fixed)

- Initial status: 022 NOT FIXED. An experimental change serialized all cart mutations with the existing purchase Web Lock. A two-tab Chromium fixture using the actual transpiled module showed lost additions in two runs without diagnostic logging; a run with logging passed. This is insufficient evidence to establish the precise browser or fixture cause, and does not demonstrate a reliable fix.
- The experimental application and CI changes and its temporary fixture were removed. Existing cross-tab notification improvements remain. 022 remains NOT FIXED; a durable cross-tab storage design and reliable concurrency verification are still needed, including behavior where Web Locks or storage are unavailable.

## Group 12a — cache maintenance (partial)

- Initial status: 038 NOT FIXED. Every successful set invoked a complete deserialize-and-sweep, even well below the configured entry limit.
- Changes: successful writes still enumerate cache file names, but invoke the existing full sweep only when their count exceeds the configured maximum. Reads continue to enforce expiration; explicit sweep behavior, atomic writes, per-entry size limits, and overflow eviction remain in place. Corrupt or expired entries that are not read may remain until the budget is exceeded or an explicit sweep runs.
- Files: `api/src/Core/Cache.php`, `api/tests/cache-maintenance-unit.php`, `.github/workflows/ci.yml`.
- Tests: eight isolated filesystem checks passed for below-limit behavior, reads, replacement, expiration, overflow eviction, corrupt cleanup, oversized values and temporary files; PHP syntax passed. No database was contacted.
- Final status: 038 PARTIAL. Cache churn at the entry limit still triggers full sweeps; representative workload measurements, multi-process behavior, and Windows replacement failure paths remain to be verified.

## Database verification planning - ISSUE-037 and ISSUE-043 (not fixed)

- Current source evidence: `CheckoutAbuseGuard` counts pending, unpaid, unreleased orders through `LOWER(email)` and `REGEXP_REPLACE(phone, ...)` OR predicates. The inspected snapshot exposes orders indexes for user, status, coupon and lookup token, but not normalized contacts. `MigrationRunner::baseline()` still creates/uses history and records pending filenames without a schema-capability gate.
- Documentation: expanded `docs/runbooks/isolated-database-verification-plan.md` with mandatory isolated-target identity gates, least-privilege account phases, synthetic fixture/output rules, the exact ISSUE-037 measurement matrix, and an ISSUE-043 `INFORMATION_SCHEMA` capability/rejection contract.
- Safety: no database connection, database creation, migration, fixture insertion, schema mutation, provider call, deployment, or destructive test occurred. Future isolated target creation, schema loading/migration, fixture writes/testing and cleanup each require explicit authorization.
- Status: 037 and 043 remain NOT FIXED. Database-free comparator tests are specified but not implemented in this planning group; real-engine evidence is still required.

## Hardened isolated verification plan - ISSUE-037 and ISSUE-043 (not fixed)

- Current source evidence: `MigrationRunner::baseline()` calls `ensureTrackingTable()` before it lists and records pending files, so the current operation can mutate migration history infrastructure before a capability check. `api/tests/run-api-tests.php` has a target-name guard, but can fall back to `api/.env`/`root`, opens an administrative no-database connection, drops/recreates its target and creates additional scratch databases.
- Documentation: revised `docs/runbooks/isolated-database-verification-plan.md` into five explicit authorization stages. It now requires pre-provisioning local-instance identity, a distinct provisioner and schema-scoped runtime account, a dedicated-account TCP identity gate, an immutable 001-026 capability manifest, checksum/history validation before any baseline write, and separately authorized cleanup.
- Safety decision: the existing destructive API runner is not approved for isolated verification. The plan defines a separate fail-closed runner that rejects `.env` fallback, defaults, root, unapproved host/port/transport/account/database, database-level directives and non-isolated output paths before PDO or DDL/DML.
- Status: no database connection, account/database creation, migration, fixture insertion, database-free implementation test, or cleanup occurred. ISSUE-037 and ISSUE-043 remain NOT FIXED.

## Database-free safety implementation - ISSUE-037 and ISSUE-043 (partial)

- Changes: added `BaselineCapabilityValidator` with a versioned 026 snapshot manifest, deterministic table/column/type/nullability/index-order/uniqueness/foreign-key/delete-rule/checksum comparison, and range-bounded pending selection. `MigrationRunner::baseline()` now completes its read-only comparison before `ensureTrackingTable()` and only records files through the supported range. Added non-connecting `IsolatedDatabaseConfig` and `CheckoutBenchmarkPlan` foundations.
- Tests: `api/tests/database-safety-unit.php` passed 21 checks. It uses controlled arrays only; no PDO, database connection, SQL execution, migration or fixture write occurs. It covers matching capability data, all requested schema rejection classes, checksum/range rejection, source-order regression protection, fail-closed configuration cases and guest/authenticated benchmark record preparation.
- Status: 037 and 043 are PARTIALLY FIXED. The source and database-free evidence do not prove real INFORMATION_SCHEMA compatibility, account/transport identity, tracking-table non-creation on a real rejected baseline, or query performance. Those remain isolated-database authorization prerequisites.

## Database-free safety verification follow-up (partial)

- Confirmed and corrected defects: the initial range validator did not require every 001-026 filename, and the isolated configuration foundation did not require an explicit transport or project-local output root. The validator now rejects missing intermediate files; `IsolatedDatabaseConfig` requires `tcp`, `127.0.0.1`, an exact run-derived database/account, expected authenticated user, and `tmp/database-verification` below the supplied project root.
- Tests: `php api/tests/database-safety-unit.php` passed 27 checks after the corrections. The inspected `php api/tests/run-unit-tests.php` entry point was run with `LB_UNIT_OUTPUT_ROOT` under project `tmp` and passed 302/302. Neither runner opens PDO or uses `api/.env` in the exercised path.
- Safety: no database connection, schema operation, account/database creation, migration, fixture or destructive legacy API runner execution occurred.

## Catalog validation consolidation - ISSUE-068 (partial)

- Changes: removed unused duplicate product/variant boundary validation from `ProductsController`, making `ProductService` the single source for the existing delegated rules. `assertProductBoundary()` now explicitly rejects a non-array `variants` value instead of leaving that malformed shape to transport-specific handling.
- Tests: PHP syntax checks for controller, service and focused test passed; `php api/tests/product-service-validation-unit.php` passed; `php api/tests/input-type-unit.php` passed 15 cases; focused `git diff --check` passed.
- Status: 068 remains PARTIALLY FIXED. Catalog persistence, transaction and image/provider behavior still require isolated database/provider or authenticated HTTP verification.

- Follow-up verification: extended the focused service test with source-level guards for `store`, `update`, `storeVariant`, and `updateVariant` delegation plus absence of duplicate controller validators. This verifies the safe refactor seam only; repositories require a database-backed controller construction, so it does not claim HTTP or persistence behavior.

## Live storefront image resilience (partial)

- Live evidence supplied from the local Next.js session on 2026-11-01 showed the image optimizer receiving a Cloudinary `404` for a catalog image and rendering a broken product visual. The API health endpoint was reachable in that same local browser session. The agent execution environment could reach the frontend but is isolated from the user's API loopback listener, so that network boundary is not treated as an API failure.
- Investigation: the API currently returns five stored Cloudinary delivery URLs for 11 catalog products. The known broken reference is `tanger`'s main JPEG (`.../v1788723166/lucebianca/products/tzvmximpacvmc09nj3sd.jpg`), which is also returned by its detail endpoint. `CloudinaryService` stores the SDK-provided `secure_url` directly; no application URL transformation was found. The execution environment cannot make HTTPS egress to Cloudinary (socket access denied before an HTTP response), so it cannot independently recheck the supplied browser `404`. This is consistent with a stale/missing remote asset, not a demonstrated application URL-construction defect.
- Changes: `ProductCard` now switches a failed remote product image to an accessible initial-letter fallback after its image error event. `Gallery` now tracks failed image IDs and replaces only failed detail-gallery slides with an accessible fallback, leaving available slides intact. A shared `ProductThumbnail` now handles failed URLs in the Cart Drawer, full Cart page, header search results and authenticated admin product-image previews. Failed URLs replace their image once per component instance; a changed URL is allowed a fresh request. These changes preserve product links, names, variant details, quantities, prices and image URLs; they do not alter product records or call Cloudinary.
- Files: `frontend/src/components/product-thumbnail.tsx`, `frontend/src/components/header.tsx`, `frontend/src/app/cart/cart-view.tsx`, `frontend/src/app/admin/(protected)/products/product-form.tsx`, `frontend/src/app/shop/product-card.tsx`, `frontend/src/app/product/[slug]/gallery.tsx`, `frontend/tests/product-thumbnail-fallback.mjs`, `frontend/tests/product-card-image-fallback.mjs`, `frontend/tests/gallery-image-fallback.mjs`.
- Tests: all three focused synthetic rendering tests passed for image-error and fallback states, including consumer assertions for the Cart Drawer, Cart page, search results and admin preview; ESLint and TypeScript passed for the changed components; `git diff --check` passed. Live read-only checks returned HTTP 200 for `/`, `/shop`, `/shop` search/category/pagination states, `/product/tanger`, `/product/tangere`, `/shipping`, `/privacy`, `/checkout`, `/cart`, `/wishlist`, `/account`, `/login`, `/register`, API health, public settings, payment configuration, categories, paginated products, arrivals, offers, details and safe filter combinations. Assertions passed for catalog pagination, name search, empty search, category filtering, size/color/price filtering, endpoint limits, detail shape, empty cart, signed-out wishlist, unknown product 404, unauthenticated API boundaries, and the current `tanger` slug / `oussama` display-name record. The automated browser host was unavailable, so this does not prove browser interaction, image-error transition, responsive layout, cart mutations or forms. Manual confirmation: add `/product/tanger` to the cart, open the drawer and cart page, then confirm the labeled fallback appears while the product link, variant details, quantity controls and price remain usable.
- Status: no original issue status changes. This is customer-visible resilience for provider-side missing assets; it does not resolve the separate asset-ownership, reconciliation or Cloudinary lifecycle requirements in 029 and 033.
