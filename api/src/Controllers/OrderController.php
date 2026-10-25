<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\ConflictException;
use App\Core\Request;
use App\Core\ValidationException;
use App\Repositories\SettingsRepository;
use App\Services\OrderService;

/**
 * OrderController — placing and reading orders.
 *
 * Guest checkout supported (orders.user_id is NULL — spec section 4).
 * store() accepts 'cod', 'whatsapp', and 'card' payment methods. Card payments
 * create orders with payment_status='pending' — frontend must initiate payment
 * via POST /api/payments/initiate. Reading/cancelling an order requires
 * current customer ownership or its single-purpose guest lookup token.
 *
 * A logged-in customer's order is attributed to their account: when the
 * request carries a valid customer Bearer token, orders.user_id is set so the
 * order appears on /account. An absent token allows guest checkout; an
 * invalid supplied token is rejected so expired sessions cannot lose ownership.
 */
final class OrderController extends Controller
{
    private OrderService $orders;

    public function __construct()
    {
        $this->orders = new OrderService();
    }

    /**
     * POST /api/orders — place an order (COD / WhatsApp / Card).
     *
     * Body: {"customer_name": "...", "phone": "...", "email": "...", "shipping_address": "...",
     *        "city": "...", "postal_code": "...",
     *        "payment_method": "cod"|"whatsapp"|"card",
     *        "items": [{"variant_id": 6, "quantity": 2}]}
     *
     * For card payments: order is created with payment_status='pending'.
     * Frontend must then call POST /api/payments/initiate to redirect to CMI.
     *
     * @return never 201 with the created order (+ items), 422 on invalid
     *               input, 409 on stock conflict (nothing partially created).
     */
    public function store(Request $request): never
    {
        try {
            foreach (['customer_name', 'phone', 'email', 'shipping_address', 'city', 'postal_code', 'payment_method', 'coupon_code'] as $field) {
                if ($request->input($field) !== null && !is_string($request->input($field))) {
                    throw new ValidationException([$field => 'Must be text.']);
                }
            }
            $order = $this->orders->placeOrder(
                trim((string) $request->input('customer_name', '')),
                trim((string) $request->input('phone', '')),
                trim((string) $request->input('email', '')),
                trim((string) $request->input('shipping_address', '')),
                trim((string) $request->input('city', '')),
                trim((string) $request->input('postal_code', '')),
                (string) $request->input('payment_method', ''),
                is_array($request->input('items')) ? $request->input('items') : [],
                $this->authenticatedCustomerId($request, true),
                trim((string) $request->input('coupon_code', '')) ?: null,
                is_string($request->header('Idempotency-Key')) ? $request->header('Idempotency-Key') : null,
                is_array($request->input('expected_quote')) ? $request->input('expected_quote') : null
            );
        } catch (\App\Core\QuoteChangedException $e) {
            $this->error($e->getMessage(), 409, ['code' => 'quote_changed', 'quote' => $e->quote]);
        } catch (\App\Core\RateLimitException $e) {
            header('Retry-After: ' . $e->retryAfter);
            $this->error($e->getMessage(), 429, ['retry_after' => $e->retryAfter]);
        } catch (ValidationException $e) {
            $this->error($e->getMessage(), 422, ['errors' => $e->errors()]);
        } catch (ConflictException $e) {
            $this->error($e->getMessage(), 409);
        }

        $this->json(['data' => $order->toArray()], 201);
    }

    /**
     * Resolves an optional authenticated customer id from the request.
     *
     * Missing credentials allow guest checkout. Placement rejects supplied
     * invalid credentials; optional reads fall back to guest-token lookup,
     * preserving 404 privacy. Infrastructure failures always propagate.
     *
     * @return int|null The customer id, or null for a guest order.
     */
    private function authenticatedCustomerId(Request $request, bool $requireValidIfPresent = false): ?int
    {
        $token = $request->bearerToken();
        if ($token === null) {
            if ($requireValidIfPresent && $request->header('Authorization') !== null) {
                $this->error('Invalid or expired token.', 401);
            }
            return null;
        }

        try {
            $claims = Auth::verifyCustomer($token);
        } catch (\App\Core\InvalidCredentialsException) {
            if ($requireValidIfPresent) {
                $this->error('Your session has ended. Please sign in again.', 401);
            }
            return null;
        }

        if (($claims['role'] ?? '') !== 'user' || !isset($claims['sub'])) {
            return null;
        }

        return (int) $claims['sub'];
    }

    /**
     * GET /api/orders/{id} — retrieve a single order for the confirmation page.
     *
     * Privacy: guest orders require `?token=<lookup_token>` (single-purpose,
     * non-guessable, returned once at creation). Owned orders (user_id NOT NULL)
     * require either matching ownership (Bearer user JWT) or the same token as
     * fallback. Returns 404 on failure to hide existence (no enumeration).
     *
     * @return never 200 with the order (+ items), 404 when not found or not authorized.
     */
    public function show(Request $request, array $params): never
    {
        $orderId = (int) ($params['id'] ?? 0);
        if ($orderId < 1) {
            $this->error('Order not found.', 404);
        }

        $providedToken = $this->extractLookupToken($request);
        $authenticatedUserId = $this->authenticatedCustomerId($request);

        // Use authorized lookup to hide existence on failure.
        $order = $this->orders->getOrderAuthorized($orderId, $authenticatedUserId, $providedToken);

        if ($order === null) {
            $this->error('Order not found.', 404);
        }

        // Strip lookup_token from guest responses unless the caller
        // presented the token (they already have it). Keep it in the
        // model for internal use but don't echo it unnecessarily.
        $data = $order->toArray();
        if ($providedToken === null || $providedToken === '') {
            unset($data['lookup_token']);
        }

        $this->json(['data' => $data]);
    }

    /**
     * GET /api/orders/{id}/invoice.pdf â€” private delivery invoice.
     *
     * Uses the exact same authorization as an order view: either the order
     * owner Bearer token or its unguessable guest lookup token. A failure is
     * deliberately a 404 so order IDs cannot be enumerated.
     */
    public function invoice(Request $request, array $params): never
    {
        $orderId = (int) ($params['id'] ?? 0);
        if ($orderId < 1) {
            $this->error('Order not found.', 404);
        }

        $order = $this->orders->getOrderAuthorized(
            $orderId,
            $this->authenticatedCustomerId($request),
            $this->extractLookupToken($request)
        );
        if ($order === null) {
            $this->error('Order not found.', 404);
        }

        $pdf = $this->premiumInvoicePdf($order);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="luce-bianca-order-' . $order->id . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        echo $pdf;
        exit;
    }

    /** Creates an A4, printable delivery invoice without an external runtime dependency. */
    private function premiumInvoicePdf(\App\Models\Order $order): string
    {
        $money = static fn (string $amount): string => number_format((float) $amount, 2, '.', ',') . ' MAD';
        $store = (new SettingsRepository())->getMultiple(['store_email', 'store_phone']);
        $contact = array_values(array_filter([
            trim((string) ($store['store_email'] ?? '')),
            trim((string) ($store['store_phone'] ?? '')),
        ], static fn (string $value): bool => $value !== ''));
        $status = ucfirst($order->status);
        $method = $order->paymentMethod === 'whatsapp' ? 'WhatsApp order' : ($order->paymentMethod === 'cod' ? 'Cash on delivery' : 'Card payment');
        $payment = ucfirst($order->paymentStatus);
        $items = array_values($order->items);
        $customerLines = $this->pdfWrap($order->customerName, 32);
        $addressLines = $this->pdfWrap(trim($order->shippingAddress . ', ' . $order->city . ' ' . $order->postalCode), 42);
        $customerBlockRows = max(count(array_merge($customerLines, [$order->phone], $addressLines)), 4);
        // Split on calculated row heights. The prior fixed eight-item slice
        // could put a set of long product names into the footer field; this
        // packs every product onto a page with room for totals and footer.
        $chunks = $this->pdfItemPages($items, max(160, 672 - max(94, 32 + ($customerBlockRows * 14)) - 42 - 230), 374);
        if ($chunks === []) $chunks = [[]];
        $pages = [];

        foreach ($chunks as $pageIndex => $pageItems) {
            $lastPage = $pageIndex === count($chunks) - 1;
            // An intentionally quiet frame makes the white A4 field feel
            // finished without boxing the document into an accounting form.
            $c = "0.55 G 0.35 w 42 42 511 758 re S\n0.13 g 54 781 487 0.6 re f\n";
            // The XObject is the existing transparent storefront logo, not a
            // recreated mark. Its soft mask preserves the original artwork.
            $c .= "q 54 0 0 36 54 711 cm /Im1 Do Q\n" . $this->pdfText('F2', 19, 118, 743, 'Luce Bianca');
            $c .= $this->pdfText('F1', 7, 119, 728, 'CASUAL LUXURY  /  MOROCCO', '0.36 g');
            $c .= $this->pdfTextRight('F3', 19, 520, 746, 'DELIVERY INVOICE');
            $c .= $this->pdfTextRight('F1', 8, 520, 729, 'INVOICE  LB-' . str_pad((string) $order->id, 6, '0', STR_PAD_LEFT), '0.36 g');
            $c .= $this->pdfTextRight('F1', 8, 520, 715, 'ORDER  #' . $order->id . '  /  ' . $this->invoiceDate($order->createdAt), '0.36 g');
            $c .= "0.67 G 0.35 w 54 696 m 541 696 l S\n";
            $y = 672;

            if ($pageIndex === 0) {
                $c .= $this->pdfText('F2', 8, 54, $y, 'DELIVERY TO', '0.25 g') . $this->pdfText('F2', 8, 322, $y, 'ORDER STATUS', '0.25 g');
                $leftLines = array_merge($customerLines, [$order->phone], $addressLines);
                $rightLines = [$status, 'PAYMENT METHOD  ' . $method, 'PAYMENT STATUS  ' . $payment];
                $max = max(count($leftLines), count($rightLines));
                for ($i = 0; $i < $max; $i++) {
                    if (isset($leftLines[$i])) $c .= $this->pdfText($i === 0 ? 'F2' : 'F1', $i === 0 ? 11 : 9, 54, $y - 18 - ($i * 14), $leftLines[$i]);
                    if (isset($rightLines[$i])) $c .= $this->pdfText($i === 0 ? 'F2' : 'F1', $i === 0 ? 10 : 8, 322, $y - 18 - ($i * 16), $rightLines[$i], $i === 0 ? '0.13 g' : '0.36 g');
                }
                $y -= max(94, 32 + ($max * 14));
            } else {
                $c .= $this->pdfText('F2', 10, 54, $y, 'ORDER ITEMS  /  CONTINUED');
                $y -= 26;
            }

            $c .= "0.13 g 54 " . ($y - 23) . " 487 23 re f\n";
            foreach ([['PRODUCT', 61], ['VARIANT', 272], ['QTY', 374], ['UNIT PRICE', 417], ['TOTAL', 493]] as [$label, $x]) {
                $c .= $this->pdfText('F2', 7, $x, $y - 16, $label, '1 1 1 rg');
            }
            $c .= "0 g\n";
            $y -= 42;
            foreach ($pageItems as $item) {
                $nameLines = $this->pdfWrap((string) ($item['product_name'] ?? 'Product'), 34);
                $rowHeight = max(30, count($nameLines) * 12 + 12);
                foreach ($nameLines as $lineIndex => $line) $c .= $this->pdfText($lineIndex === 0 ? 'F2' : 'F1', $lineIndex === 0 ? 9 : 8, 61, $y - ($lineIndex * 12), $line);
                $variant = trim((string) ($item['size'] ?? '') . ' / ' . (string) ($item['color'] ?? ''));
                $quantity = (int) ($item['quantity'] ?? 0);
                $unit = (string) ($item['price_at_purchase'] ?? '0.00');
                $c .= $this->pdfText('F1', 8, 272, $y, $variant ?: '-', '0.25 g');
                $c .= $this->pdfTextRight('F1', 9, 391, $y, (string) $quantity, '0.13 g');
                $c .= $this->pdfTextRight('F1', 8, 474, $y, $money($unit), '0.13 g');
                $c .= $this->pdfTextRight('F2', 8, 533, $y, $money(number_format((float) $unit * $quantity, 2, '.', '')), '0.13 g');
                $c .= "0.78 G 0.3 w 54 " . ($y - $rowHeight + 7) . " m 541 " . ($y - $rowHeight + 7) . " l S\n";
                $y -= $rowHeight;
            }

            if ($lastPage) {
                $y -= 18;
                $c .= "0.13 G 0.6 w 331 " . ($y + 4) . " m 541 " . ($y + 4) . " l S\n";
                foreach ([['Subtotal', $order->subtotalAmount], ['Discount', $order->discountAmount], ['Shipping', $order->shippingCost]] as $lineIndex => [$label, $amount]) {
                    $lineY = $y - 18 - ($lineIndex * 18);
                    $c .= $this->pdfText('F1', 8, 351, $lineY, $label, '0.25 g');
                    $c .= $this->pdfTextRight('F1', 8, 533, $lineY, $money($amount), '0.13 g');
                }
                $c .= "0.13 G 0.6 w 351 " . ($y - 67) . " m 541 " . ($y - 67) . " l S\n";
                $c .= $this->pdfText('F2', 9, 351, $y - 84, 'GRAND TOTAL');
                $c .= $this->pdfTextRight('F3', 14, 533, $y - 85, $money($order->totalAmount));
            }
            // A footer anchored in the lower page field resolves the A4's
            // whitespace with brand presence, without stretching order data.
            $c .= "0.67 G 0.35 w 54 111 m 541 111 l S\n";
            $c .= $this->pdfText('F2', 9, 54, 91, 'Thank you for shopping with Luce Bianca.');
            $c .= $this->pdfText('F1', 7, 54, 76, 'This delivery invoice is generated from your confirmed order details.', '0.36 g');
            if ($contact !== []) $c .= $this->pdfText('F1', 7, 54, 61, implode('  /  ', $contact), '0.36 g');
            $c .= $this->pdfTextRight('F1', 7, 541, 61, 'PAGE ' . ($pageIndex + 1) . ' / ' . count($chunks), '0.36 g');
            $pages[] = $c;
        }
        return $this->pdfDocument($pages);
    }

    /** @param list<array<string,mixed>> $items @return list<list<array<string,mixed>>> */
    private function pdfItemPages(array $items, int $firstCapacity, int $continuationCapacity): array
    {
        $pages = []; $page = []; $used = 0; $capacity = $firstCapacity;
        foreach ($items as $item) {
            $height = max(30, count($this->pdfWrap((string) ($item['product_name'] ?? 'Product'), 34)) * 12 + 12);
            if ($page !== [] && $used + $height > $capacity) {
                $pages[] = $page; $page = []; $used = 0; $capacity = $continuationCapacity;
            }
            $page[] = $item; $used += $height;
        }
        if ($page !== []) $pages[] = $page;
        return $pages;
    }

    private function invoiceDate(string $stored): string
    {
        try {
            return (new \DateTimeImmutable($stored))->format('d M Y, H:i');
        } catch (\Throwable) {
            return $stored;
        }
    }

    /** @return list<string> */
    private function pdfWrap(string $text, int $limit): array
    {
        $words = preg_split('/\\s+/', trim($text)) ?: [];
        $lines = []; $line = '';
        foreach ($words as $word) {
            if (strlen($line . ' ' . $word) > $limit && $line !== '') { $lines[] = $line; $line = $word; }
            else $line = trim($line . ' ' . $word);
        }
        if ($line !== '') $lines[] = $line;
        return $lines ?: ['-'];
    }

    private function pdfText(string $font, int $size, float $x, float $y, string $text, string $color = '0 g'): string
    {
        $text = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text) ?: '';
        $text = preg_replace('/[^\\x20-\\x7E]/', '?', $text) ?? '';
        $text = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
        return "{$color}\nBT /{$font} {$size} Tf 1 0 0 1 {$x} {$y} Tm ({$text}) Tj ET\n";
    }

    /** Right-aligns money and quantity columns with stable tabular positions. */
    private function pdfTextRight(string $font, int $size, float $right, float $y, string $text, string $color = '0 g'): string
    {
        // Built-in Helvetica/Times have no measurement API. This conservative
        // average keeps numeric columns aligned and leaves the page margin.
        $width = strlen($text) * $size * ($font === 'F3' ? 0.52 : 0.50);
        return $this->pdfText($font, $size, max(54, $right - $width), $y, $text, $color);
    }

    /** @param list<string> $pages */
    private function pdfDocument(array $pages): string
    {
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', ''];
        $pageObjectNumbers = []; $contentObjectNumbers = [];
        foreach ($pages as $page) { $pageObjectNumbers[] = count($objects) + 1; $objects[] = ''; $contentObjectNumbers[] = count($objects) + 1; $objects[] = '<< /Length ' . strlen($page) . " >>\nstream\n{$page}endstream"; }
        $objects[1] = '<< /Type /Pages /Kids [' . implode(' ', array_map(static fn (int $n): string => "{$n} 0 R", $pageObjectNumbers)) . '] /Count ' . count($pages) . ' >>';
        $fontBase = count($objects) + 1;
        $imageBase = $fontBase + 3;
        foreach ($pageObjectNumbers as $index => $number) $objects[$number - 1] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 ' . $fontBase . ' 0 R /F2 ' . ($fontBase + 1) . ' 0 R /F3 ' . ($fontBase + 2) . ' 0 R >> /XObject << /Im1 ' . $imageBase . ' 0 R >> >> /Contents ' . $contentObjectNumbers[$index] . ' 0 R >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Times-Bold >>';
        [$logo, $alpha] = array_pad(explode('%ALPHA%', $this->pdfLogoObject(), 2), 2, '');
        if ($alpha !== '' && preg_match('/\/Width (\d+) \/Height (\d+)/', $logo, $dimensions) === 1) {
            $logo = str_replace('/SMask 0 0 R', '/SMask ' . ($imageBase + 1) . ' 0 R', $logo);
            $objects[] = $logo;
            $objects[] = '<< /Type /XObject /Subtype /Image /Width ' . $dimensions[1] . ' /Height ' . $dimensions[2] . ' /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length ' . strlen($alpha) . " >>\nstream\n" . $alpha . "\nendstream";
        } else {
            $objects[] = $logo;
        }
        $pdf = "%PDF-1.4\n"; $offsets = [0];
        foreach ($objects as $index => $object) { $offsets[] = strlen($pdf); $pdf .= ($index + 1) . " 0 obj\n{$object}\nendobj\n"; }
        $xref = strlen($pdf); $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) $pdf .= sprintf('%010d 00000 n ', $offsets[$i]) . "\n";
        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    /** Embeds the existing RGBA logo as a modest, print-safe RGB image plus alpha mask. */
    private function pdfLogoObject(): string
    {
        $path = dirname(__DIR__, 3) . '/frontend/public/logo.png';
        $png = @file_get_contents($path);
        if ($png === false || substr($png, 0, 8) !== "\x89PNG\r\n\x1A\n") {
            // A transparent 1px fallback preserves a valid PDF if deployment
            // omitted the shared public asset.
            return "<< /Type /XObject /Subtype /Image /Width 1 /Height 1 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Length 9 >>\nstream\n\x78\x9C\x63\x60\x60\x00\x00\x00\x03\x00\x01\nendstream%ALPHA%";
        }
        $offset = 8; $ihdr = null; $idat = '';
        while ($offset + 12 <= strlen($png)) {
            $length = unpack('N', substr($png, $offset, 4))[1];
            $type = substr($png, $offset + 4, 4);
            $data = substr($png, $offset + 8, $length);
            if ($type === 'IHDR') $ihdr = $data;
            if ($type === 'IDAT') $idat .= $data;
            $offset += 12 + $length;
            if ($type === 'IEND') break;
        }
        $header = $ihdr === null ? [] : unpack('Nwidth/Nheight/Cbit/Ctype/Ccompression/Cfilter/Cinterlace', $ihdr);
        if (($header['bit'] ?? 0) !== 8 || ($header['type'] ?? 0) !== 6 || ($header['interlace'] ?? 1) !== 0) {
            return "<< /Type /XObject /Subtype /Image /Width 1 /Height 1 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Length 9 >>\nstream\n\x78\x9C\x63\x60\x60\x00\x00\x00\x03\x00\x01\nendstream%ALPHA%";
        }
        $raw = zlib_decode($idat);
        if ($raw === false) throw new \RuntimeException('The storefront logo could not be decoded for the invoice.');
        $width = (int) $header['width']; $height = (int) $header['height']; $rowBytes = $width * 4; $previous = str_repeat("\0", $rowBytes); $cursor = 0;
        $rgb = ''; $alpha = ''; $factor = max(1, (int) ceil($width / 384)); $outWidth = (int) ceil($width / $factor); $outHeight = (int) ceil($height / $factor);
        for ($row = 0; $row < $height; $row++) {
            $filter = ord($raw[$cursor++]); $scan = substr($raw, $cursor, $rowBytes); $cursor += $rowBytes; $recon = str_repeat("\0", $rowBytes);
            for ($x = 0; $x < $rowBytes; $x++) {
                $left = $x >= 4 ? ord($recon[$x - 4]) : 0; $up = ord($previous[$x]); $upperLeft = $x >= 4 ? ord($previous[$x - 4]) : 0; $value = ord($scan[$x]);
                if ($filter === 1) $value = ($value + $left) & 255;
                elseif ($filter === 2) $value = ($value + $up) & 255;
                elseif ($filter === 3) $value = ($value + intdiv($left + $up, 2)) & 255;
                elseif ($filter === 4) { $p = $left + $up - $upperLeft; $pa = abs($p - $left); $pb = abs($p - $up); $pc = abs($p - $upperLeft); $value = ($value + ($pa <= $pb && $pa <= $pc ? $left : ($pb <= $pc ? $up : $upperLeft))) & 255; }
                $recon[$x] = chr($value);
            }
            if ($row % $factor === 0) for ($pixel = 0; $pixel < $width; $pixel += $factor) { $i = $pixel * 4; $rgb .= $recon[$i] . $recon[$i + 1] . $recon[$i + 2]; $alpha .= $recon[$i + 3]; }
            $previous = $recon;
        }
        $rgb = gzcompress($rgb, 9); $alpha = gzcompress($alpha, 9);
        return '<< /Type /XObject /Subtype /Image /Width ' . $outWidth . ' /Height ' . $outHeight . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode /SMask 0 0 R /Length ' . strlen($rgb) . " >>\nstream\n" . $rgb . "\nendstream\n%ALPHA%" . $alpha;
    }

    /**
     * POST /api/orders/{id}/cancel — customer/guest cancellation with stock restore.
     *
     * Authorized the same way as show() (ownership or lookup token, 404 to
     * hide existence). Allowed only from pending/processing on UNPAID orders;
     * shipped/delivered/cancelled → 409, paid → 409 (refund first — see
     * OrderService::cancelOrder). Restores reserved stock exactly once
     * (inventory policy). Cancellation is terminal (status=cancelled).
     *
     * @return never 200 with the cancelled order, 404 when not found/unauthorized, 409 when not cancellable.
     */
    public function cancel(Request $request, array $params): never
    {
        $orderId = (int) ($params['id'] ?? 0);
        if ($orderId < 1) {
            $this->error('Order not found.', 404);
        }
        $providedToken = $this->extractLookupToken($request);
        // Body lookup_token for POST cancel.
        if ($providedToken === null) {
            $bodyToken = $request->input('lookup_token');
            if (is_string($bodyToken) && $bodyToken !== '') {
                $providedToken = trim($bodyToken);
            }
        }
        $authenticatedUserId = $this->authenticatedCustomerId($request);
        $authorized = $this->orders->getOrderAuthorized($orderId, $authenticatedUserId, $providedToken);
        if ($authorized === null) {
            $this->error('Order not found.', 404);
        }
        try {
            $cancelled = $this->orders->cancelOrder($orderId);
        } catch (ConflictException $e) {
            $this->error($e->getMessage(), 409);
        }
        $data = $cancelled->toArray();
        if ($providedToken === null || $providedToken === '') {
            unset($data['lookup_token']);
        }
        $this->json(['data' => $data]);
    }

    /**
     * Extracts the single-purpose lookup token from query `?token=` or
     * header `X-Order-Token` (narrowly scoped, not Authorization).
     */
    private function extractLookupToken(Request $request): ?string
    {
        $token = $request->query('token');
        if (is_string($token) && $token !== '') {
            return trim($token);
        }
        $header = $request->header('X-Order-Token');
        if (is_string($header) && $header !== '') {
            return trim($header);
        }
        return null;
    }
}
