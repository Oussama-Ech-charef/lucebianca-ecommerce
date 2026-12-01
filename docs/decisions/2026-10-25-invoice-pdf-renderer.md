# 2026-10-25 — Unicode invoice renderer (P01)

## Context

`OrderController::invoice()` authorized owner/guest-token access correctly, but
then called a handwritten PDF assembler in the controller. That assembler:

- converted UTF-8 to Windows-1252 and replaced every remaining byte with `?`,
  so Arabic was lost and French accents degraded;
- wrapped by byte count only, so uninterrupted names/identifiers crossed into
  quantity and price columns;
- decoded, downscaled, filtered and recompressed the 1536×1024 storefront logo
  on every download using byte-level PHP loops;
- embedded only built-in Type 1 fonts, with no Unicode or bidi pipeline.

The remediation keeps the established invoice contract: same route, same
private response headers, same owner/guest-token authorization, same order
snapshots and totals.

## Decision

Use **TCPDF 6.11.4** for document generation only. Keep authorization and
response headers at the HTTP boundary in `OrderController::invoice()`. Put
document layout in `App\Services\InvoicePdfRenderer` and metric-driven wrapping
in `App\Services\InvoiceTextWrapper`.

### Why TCPDF

- PHP-only and compatible with the deployed PHP 8.5 environment.
- Embedded TrueType fonts, Unicode (UTF-16BE) text, Arabic shaping and bidi
  layout without `intl` or a browser runtime.
- Supports Type0/ToUnicode output needed for accessible text extraction.
- Can consume a prepared RGB PNG without GD/Imagick (the current PHP build has
  neither extension).
- No new service, headless browser or external API call on the download path.

The package is marked abandoned upstream in favour of `tecnickcom/tc-lib-pdf`.
It is therefore pinned to the reviewed `6.11.4` release rather than accepting
future drift. Migration to `tc-lib-pdf` is a follow-up dependency decision, not
part of P01. The pin intentionally triggers Composer's
`exact version constraints should be avoided` advisory; that is the control,
not an oversight.

### Licensing

- TCPDF: **LGPL-3.0-or-later** (`api/vendor/tecnickcom/tcpdf/LICENSE.TXT`).
- Bundled DejaVu fonts: permissive Bitstream Vera/DejaVu licence
  (`api/vendor/tecnickcom/tcpdf/fonts/dejavu-fonts-ttf-2.34/LICENSE`);
  DejaVu changes are public domain.
- `composer audit --working-dir=api --locked --no-interaction` reported no
  security advisories at implementation time.

No font files were added outside the dependency. Distribution/deployment must
continue to honour the LGPL notice and font copyright notice already shipped
in `api/vendor`.

### Fonts and text

- Body/table/footer: `dejavusans` (regular) and `dejavusansb` (bold).
- Brand/title/grand total: `dejavuserifb`.
- TCPDF is constructed with Unicode enabled and font subsetting enabled.
- Text is measured with the selected font's real metrics. Spaces are
  normalised, explicit newlines are retained, and overlong tokens hard-break at
  PCRE `\X` grapheme-cluster boundaries so combining marks and emoji sequences
  stay with their base.
- Arabic is shaped by TCPDF into contextual presentation forms. Extracted text
  therefore contains presentation forms, not necessarily the original
  codepoints; tests assert Arabic-script presence and visual RTL readability
  rather than byte equality with the input.

### Logo

`frontend/public/logo.png` remains the storefront source. The invoice uses a
prepared `api/resources/invoice-logo.png`:

- 256×189, RGB (PNG colour type 2), no alpha/`tRNS`;
- derived from the source's visible artwork and scaled for the existing 54×36
  placement;
- flattened onto white because the invoice page is white and TCPDF without
  GD/Imagick rejects alpha PNGs.

The per-request path therefore reads a small prepared asset and never decodes
or downsamples the 1.84 MB full-resolution storefront image. No second
application cache was added; TCPDF already owns document/image/font handling,
and ISSUE-039 explicitly warns against duplicating that cache.

### Layout and pagination

The previous geometry is preserved: A4 portrait, 42 pt frame, storefront
header, delivery/status blocks, dark table header, product/variant/quantity/
unit-price/line-total columns, totals only on the final page, and the footer
with store contact and `PAGE n / m`.

Column positions were tightened for the Unicode font metrics:

| Column | Right edge | Width |
|---|---:|---:|
| Product | 244 | 190 |
| Variant | 338 | 82 |
| Qty | 372 | 60 |
| Unit price | 448 | 70 |
| Line total | 533 | 79 |

Rows are packed using their measured height. The final page reserves space for
the totals block; non-final pages use the full item field. The grand-total
amount selects 14/12/11/10/9/8 pt type so it remains clear of the
`GRAND TOTAL` label.

## Compatibility and preserved behaviour

- Route and URL unchanged: `GET /api/orders/{id}/invoice.pdf`.
- Authorization unchanged: owner Bearer token or the order's lookup token;
  every failure is a 404 to avoid enumeration.
- Response headers unchanged: `application/pdf`, attachment filename,
  `Content-Length`, `Cache-Control: private, no-store, max-age=0`,
  `X-Content-Type-Options: nosniff`.
- Order data comes from the order/item snapshots; prices and totals are not
  recomputed from live catalog data.
- No checkout, payment, inventory, ownership or guest-token logic changed.

## Verification

Executed on 2026-10-25 from
`C:\Users\ULTRA PC\Desktop\lucebianca`:

```text
php api/tests/run-unit-tests.php
Unit tests: 255/255 passed

php api/tests/run-api-tests.php
API tests: 679/679 passed
Test database dropped.

composer audit --working-dir=api --locked --no-interaction
No security vulnerability advisories found.
```

The invoice suites cover wrapper metrics, 150-character unbroken identifiers,
combining marks, Arabic/French preservation, embedded fonts/ToUnicode, the
256×189 RGB logo, multipage output, owner/guest authorization, wrong/missing
token 404s, another customer's 404, private/no-store headers, exact
`Content-Length`, and repeat downloads.

Local PyMuPDF renders at 150 dpi were inspected for:

- a one-page mixed Arabic/French invoice with two items;
- a five-page invoice with 18 long multilingual rows, including a
  150-character uninterrupted identifier sequence.

No column overlap or clipped row was visible; rows were not split across
pages; totals and page numbers remained on the final page.

Local repeated-render benchmark (`tmp/invoice-bench.php`, 18-item invoice,
same process, Windows/PHP 8.5.1):

```text
run 1: 164.6 ms, 199,519 bytes
run 2: 114.3 ms, 199,519 bytes
run 3: 105.8 ms, 199,519 bytes
run 4: 106.1 ms, 199,519 bytes
run 5: 107.9 ms, 199,519 bytes
min=105.8 ms avg=119.7 ms max=164.6 ms
```

These are local observations, not a production SLA. The API suite separately
asserts each repeated HTTP download stays under the test client's 5-second
timeout.

## Risks, limits and unverified assumptions

- TCPDF is abandoned upstream. Pinning is a holding control; schedule the
  `tc-lib-pdf` migration with a compatibility/regression budget.
- Production must run `composer install` with `ext-curl` and zlib available
  (as TCPDF declares/suggests). The current local PHP has both.
- TCPDF scratch files use `api/storage/cache/tcpdf` when writable and fall back
  to the system temp directory. Deployment must allow one of those paths.
- Arabic readability was visually inspected; no native-speaker review or
  screen-reader/browser PDF accessibility audit was performed.
- The logo is flattened to white. A future non-white invoice background would
  require regenerating the asset with an appropriate background or installing
  GD/Imagick.
- No production deployment, load test, or real customer invoice was used.
- The dependency was selected and installed during P01 to satisfy the prompt's
  rendering requirement. No separate written pre-approval record exists; treat
  the pinned dependency as a decision to confirm at deployment review.
