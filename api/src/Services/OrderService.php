<?php

namespace App\Services;

use App\Core\ConflictException;
use App\Core\Database;
use App\Core\ErrorLogger;
use App\Core\QuoteChangedException;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Coupon;
use App\Models\Order;
use App\Repositories\CouponRepository;
use App\Repositories\CheckoutRequestRepository;
use App\Repositories\OrderRepository;
use App\Repositories\PaymentAttemptRepository;

/**
 * OrderService — cart validation + order placement business logic.
 *
 * The cart itself is client-owned (React Context + localStorage, no server
 * session — the spec exposes only POST /api/cart + POST /api/orders). This
 * service validates a submitted cart against live variant data (authoritative
 * prices, remaining stock), then places the order atomically: orders row +
 * order_items rows + guarded stock decrement inside one transaction.
 *
 * Client-supplied prices are NEVER trusted: unit_price_at_purchase is always
 * recomputed from the variant/product (spec section 4, price_at_purchase).
 */
final class OrderService
{
    private OrderRepository $orders;
    private CouponRepository $coupons;
    private PaymentAttemptRepository $paymentAttempts;
    private CheckoutRequestRepository $checkoutRequests;
    private StripePaymentService $stripe;
    private EmailService $email;
    private NotificationService $notifications;
    private \App\Repositories\SettingsRepository $settings;
    private ?\Closure $shippingNotification;

    /** The optional notifier is an internal test seam; production uses EmailService. */
    public function __construct(?StripePaymentService $stripe = null, ?callable $shippingNotification = null)
    {
        $this->orders = new OrderRepository();
        $this->coupons = new CouponRepository();
        $this->paymentAttempts = new PaymentAttemptRepository();
        $this->checkoutRequests = new CheckoutRequestRepository();
        $this->stripe = $stripe ?? new StripePaymentService();
        $this->email = new EmailService();
        $this->notifications = new NotificationService();
        $this->settings = new \App\Repositories\SettingsRepository();
        $this->shippingNotification = $shippingNotification === null ? null : \Closure::fromCallable($shippingNotification);
    }

    /**
     * Validates a cart payload against live variant data.
     *
     * Returns a per-line report (authoritative unit price, current stock,
     * whether the requested quantity is still available) plus an overall
     * validity flag, so the frontend can show which lines need adjustment
     * instead of an opaque accept/reject.
     *
     * @param array<int, mixed> $lines Raw {variant_id, quantity, unit_price?} lines.
     *
     * @return array{lines: array<int, array<string, mixed>>, valid: bool}
     *
     * @throws ValidationException When a line is malformed.
     */
    public function validateCart(array $lines, ?string $couponCode = null): array
    {
        $normalized = $this->normalizeLines($lines);
        $rows       = $this->orders->variantsWithProducts(
            array_map(static fn (array $line): int => $line['variant_id'], $normalized)
        );

        $report = [];
        $valid  = true;

        foreach ($normalized as $line) {
            $row = $rows[$line['variant_id']] ?? null;

            if ($row === null || (int) $row['is_active'] !== 1) {
                $valid    = false;
                $report[] = [
                    'variant_id'         => $line['variant_id'],
                    'requested_quantity' => $line['quantity'],
                    'available'          => false,
                    'reason'             => $row === null ? 'variant_not_found' : 'product_unavailable',
                ];
                continue;
            }

            // Pricing rule (see sale_price migration): a valid product sale_price
            // (positive and strictly less than base_price) is the effective price
            // for every variant; otherwise fall back to variant.price ?? base_price.
            $unitPrice          = $this->effectiveUnitPrice($row);
            $stock              = (int) $row['stock_quantity'];
            $lineAvailable      = $stock >= $line['quantity'];
            $lineReport         = [
                'variant_id'         => $line['variant_id'],
                'product_id'         => (int) $row['product_id'],
                'product_name'       => (string) $row['product_name'],
                'slug'               => (string) $row['product_slug'],
                'image_url'          => $row['image_url'] ?? null,
                'size'               => (string) $row['size'],
                'color'              => (string) $row['color'],
                'sku'                => (string) $row['sku'],
                'unit_price'         => (string) $unitPrice,
                'stock_quantity'     => $stock,
                'requested_quantity' => $line['quantity'],
                'available'          => $lineAvailable,
                'available_quantity' => min($line['quantity'], $stock),
            ];

            if (isset($line['unit_price']) && $line['unit_price'] !== '') {
                $lineReport['price_changed'] = self::pricesDiffer(
                    (string) $unitPrice,
                    (string) $line['unit_price']
                );
            }

            $valid = $valid && $lineAvailable;
            $report[] = $lineReport;
        }

        $result = ['lines' => $report, 'valid' => $valid];
        if ($valid) {
            $coupon = $this->resolveCheckoutCoupon($this->normalizeCouponCode($couponCode));
            $resolved = $this->resolveCheckoutLines($normalized, $rows);
            $quote = $this->quoteForResolvedLines($resolved, $coupon);
            unset($quote['coupon']);
            $result['quote'] = $quote;
        }
        return $result;
    }

    /** Authoritative quote; coupon metadata is retained for the preview controller. */
    public function quoteCart(array $lines, ?string $couponCode = null): array
    {
        $normalized = $this->normalizeLines($lines);
        $rows = $this->orders->variantsWithProducts(array_column($normalized, 'variant_id'));
        $resolved = $this->resolveCheckoutLines($normalized, $rows);
        $coupon = $this->resolveCheckoutCoupon($this->normalizeCouponCode($couponCode));
        return $this->quoteForResolvedLines($resolved, $coupon);
    }

    /**
     * Places a reviewed checkout once. A completed identical key replays its
     * order before current stock, prices, payment settings or abuse budgets.
     */
    public function placeOrder(
        string $customerName,
        string $phone,
        string $email,
        string $shippingAddress,
        string $city,
        string $postalCode,
        string $paymentMethod,
        array $lines,
        ?int $userId = null,
        ?string $couponCode = null,
        ?string $idempotencyKey = null,
        ?array $expectedQuote = null
    ): Order {
        $customerName = trim($customerName);
        $phone = trim($phone);
        $email = strtolower(trim($email));
        $shippingAddress = trim($shippingAddress);
        $city = trim($city);
        $postalCode = trim($postalCode);
        $errors = Validator::validate(
            ['customer_name' => $customerName, 'phone' => $phone, 'email' => $email,
                'shipping_address' => $shippingAddress, 'city' => $city, 'postal_code' => $postalCode],
            ['customer_name' => ['required', ['min', 2]], 'phone' => ['required'],
                'email' => ['required', 'email'], 'shipping_address' => ['required'],
                'city' => ['required'], 'postal_code' => ['required']]
        );
        foreach (['customer_name' => [$customerName, 100], 'phone' => [$phone, 20],
            'email' => [$email, 255], 'shipping_address' => [$shippingAddress, 255],
            'city' => [$city, 100], 'postal_code' => [$postalCode, 20]] as $field => [$value, $maximum]) {
            if (mb_strlen($value) > $maximum) {
                $errors[$field] = 'Value is too long (maximum ' . $maximum . ' characters).';
            }
        }
        if ($phone !== '' && preg_match('/^[0-9+()\-\s]{8,20}$/', $phone) !== 1) {
            $errors['phone'] = 'Phone must be a valid number (8-20 digits).';
        }
        if (!in_array($paymentMethod, ['cod', 'whatsapp', 'card'], true)) {
            $errors['payment_method'] = 'Payment method must be "cod", "whatsapp", or "card".';
        }
        if ($idempotencyKey === null || preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $idempotencyKey) !== 1) {
            $errors['idempotency_key'] = 'A checkout key of 16-128 URL-safe characters is required.';
        }
        if ($expectedQuote === null) {
            $errors['expected_quote'] = 'Review the current checkout quote before placing an order.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $normalized = $this->normalizeLines($lines);
        usort($normalized, static fn (array $a, array $b): int => $a['variant_id'] <=> $b['variant_id']);
        $couponCode = $this->normalizeCouponCode($couponCode);
        $reviewedQuote = self::canonicalQuote($expectedQuote);
        $intent = ['user_id' => $userId, 'customer_name' => $customerName, 'phone' => $phone,
            'email' => $email, 'shipping_address' => $shippingAddress, 'city' => $city,
            'postal_code' => $postalCode, 'payment_method' => $paymentMethod,
            'items' => array_map(static fn (array $line): array => [
                'variant_id' => $line['variant_id'], 'quantity' => $line['quantity'],
            ], $normalized),
            'coupon_code' => $couponCode, 'expected_quote' => $reviewedQuote];
        $requestHash = hash('sha256', json_encode($intent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $keyHash = hash('sha256', $idempotencyKey);
        $pdo = Database::get();
        $lowStockAlerts = [];
        $abuseGuard = null;
        if ($pdo->inTransaction()) {
            throw new \LogicException('Checkout placement must own its transaction.');
        }
        // A contact advisory lock may wait for another checkout to commit.
        // Its subsequent abuse-count read must see that commit, rather than
        // the snapshot from an earlier catalog lookup. Quote rows stay locked.
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        try {
            $request = $this->checkoutRequests->claim($keyHash, $requestHash);
            if ($request['order_id'] !== null) {
                $order = $this->requireOrder((int) $request['order_id']);
                $pdo->commit();
                return $order;
            }

            $rows = $this->orders->variantsWithProducts(array_column($normalized, 'variant_id'), true);
            $resolved = $this->resolveCheckoutLines($normalized, $rows);
            $coupon = $this->resolveCheckoutCoupon($couponCode, true);
            $checkoutSettings = $this->settings->getMultiple(
                ['shipping_cost', 'free_shipping_threshold', 'payment_' . $paymentMethod . '_enabled', 'whatsapp_number'], true
            );
            if (($checkoutSettings['payment_' . $paymentMethod . '_enabled'] ?? '1') === '0') {
                throw new ValidationException(['payment_method' => 'This payment method is currently disabled.']);
            }
            if ($paymentMethod === 'card' && !PaymentService::isConfigured()) {
                throw new ValidationException(['payment_method' => 'Card payment is not available. Please choose Cash on Delivery or Order via WhatsApp.']);
            }
            if ($paymentMethod === 'whatsapp' && !WhatsAppRecipient::isConfiguredNumber($checkoutSettings['whatsapp_number'] ?? null)) {
                throw new ValidationException(['payment_method' => 'WhatsApp ordering is not configured. Please choose another payment method.']);
            }
            $totals = $this->quoteForResolvedLines($resolved, $coupon, $checkoutSettings);
            $publicQuote = $totals;
            unset($publicQuote['coupon']);
            if (self::canonicalQuote($publicQuote) !== $reviewedQuote) {
                throw new QuoteChangedException($publicQuote);
            }

            $abuseGuard = new CheckoutAbuseGuard();
            $abuseGuard->assertAllowed($userId, $email, $phone);
            $orderId = $this->orders->insertOrder([
                'total_amount' => $totals['total_amount'], 'subtotal_amount' => $totals['subtotal_amount'],
                'shipping_cost' => $totals['shipping_cost'], 'coupon_id' => $coupon?->id,
                'coupon_code' => $coupon?->code, 'discount_amount' => $totals['discount_amount'],
                'shipping_address' => $shippingAddress, 'city' => $city, 'postal_code' => $postalCode,
                'customer_name' => $customerName, 'phone' => $phone, 'email' => $email,
                'lookup_token' => OrderRepository::generateLookupToken(), 'payment_method' => $paymentMethod,
            ], $userId);
            foreach ($resolved['lines'] as $line) {
                $this->orders->insertItem($orderId, $line['variant_id'], $line['quantity'], $line['unit_price']);
                if (!$this->orders->decrementStock($line['variant_id'], $line['quantity'])) {
                    throw new ConflictException('Stock just ran out. Please adjust the quantity and try again.');
                }
                $remaining = (int) $rows[$line['variant_id']]['stock_quantity'] - $line['quantity'];
                if ($remaining > 0 && $remaining <= 5) {
                    $lowStockAlerts[] = ['product_name' => $line['product_name'],
                        'size' => (string) $rows[$line['variant_id']]['size'],
                        'color' => (string) $rows[$line['variant_id']]['color'], 'stock' => $remaining];
                }
            }
            $this->checkoutRequests->complete($keyHash, $orderId);
            $order = $this->requireOrder($orderId);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            $abuseGuard?->release();
        }

        foreach ($lowStockAlerts as $alert) {
            $this->notifications->notifyLowStock($alert['product_name'], $alert['size'], $alert['color'], $alert['stock']);
        }
        $this->sendOrderConfirmationEmail($order, $customerName);
        $this->notifications->notifyNewOrder($order->toArray());
        return $order;
    }

    /**
     * Fetches an order with its line items.
     *
     * @return Order|null Null when the order id does not exist.
     */
    public function getOrder(int $id): ?Order
    {
        $order = $this->orders->findById($id);
        if ($order === null) {
            return null;
        }

        $order->items = $this->orders->itemsForOrder($id);

        return $order;
    }

    /**
     * Authorized fetch for privacy-sensitive reads. Uses the repository's
     * ownership/token check and then loads items only on success. Returns
     * null on 404 to hide existence.
     */
    public function getOrderAuthorized(int $id, ?int $authenticatedUserId, ?string $providedToken): ?Order
    {
        $order = $this->orders->findAuthorized($id, $authenticatedUserId, $providedToken);
        if ($order === null) {
            return null;
        }

        $order->items = $this->orders->itemsForOrder($id);

        return $order;
    }

    /**
     * Compatibility entry point; every mutation uses the locked policy.
     * The admin path sends shipping notifications after committed changes.
     */
    public function updateStatus(int $id, array $fields): ?Order
    {
        if ($this->orders->findById($id) === null) {
            return null;
        }
        return $this->adminUpdate($id, $fields);
    }

    /** Applies validated admin fields under the same policy as callbacks. */
    public function adminUpdate(int $id, array $fields): Order
    {
        if (Database::get()->inTransaction()) {
            throw new \LogicException('Admin order updates must own their transaction so notifications follow commit.');
        }
        $notifyShipping = false;
        $releaseProof = null;
        if (($fields['status'] ?? null) === 'cancelled' || ($fields['payment_status'] ?? null) === 'failed') {
            $candidate = $this->requireOrder($id);
            if ($candidate->status === 'cancelled'
                && ($fields['status'] ?? $candidate->status) === $candidate->status
                && ($fields['payment_status'] ?? $candidate->paymentStatus) === $candidate->paymentStatus) {
                return $this->withLockedOrder($id, fn (Order $locked): Order => $this->requireOrder($locked->id));
            }
            OrderTransitionPolicy::assertAllowed($candidate, (string) ($fields['status'] ?? $candidate->status), (string) ($fields['payment_status'] ?? $candidate->paymentStatus));
            $releaseProof = $this->prepareStripeInventoryRelease($id);
        }
        $updated = $this->withLockedOrder($id, function (Order $locked) use ($id, $fields, $releaseProof, &$notifyShipping): Order {
            $targetStatus = (string) ($fields['status'] ?? $locked->status);
            $targetPayment = (string) ($fields['payment_status'] ?? $locked->paymentStatus);
            OrderTransitionPolicy::assertAllowed($locked, $targetStatus, $targetPayment);

            $statusChanged = $targetStatus !== $locked->status;
            $paymentChanged = $targetPayment !== $locked->paymentStatus;
            if (!$statusChanged && !$paymentChanged) {
                return $this->requireOrder($id);
            }
            $notifyShipping = $statusChanged && in_array($targetStatus, ['processing', 'shipped', 'delivered'], true);
            $changes = ['status' => $targetStatus, 'payment_status' => $targetPayment];
            if ($targetStatus === 'cancelled' || $targetPayment === 'failed') {
                $this->releaseLockedInventory($locked, $changes, $releaseProof);
            } else {
                $this->orders->updateStatus($id, $changes);
            }

            if ($locked->paymentMethod === 'card') {
                $attempt = $this->paymentAttempts->latestForOrder($id);
                $outcome = $targetStatus === 'cancelled' ? 'cancelled'
                    : ($paymentChanged && in_array($targetPayment, ['paid', 'failed'], true) ? $targetPayment : null);
                if ($attempt !== null && $outcome !== null) {
                    if ($attempt['status'] === 'pending' || $attempt['status'] === $outcome) {
                        $this->paymentAttempts->complete((int) $attempt['id'], $outcome);
                    } elseif ($paymentChanged && $targetPayment === 'paid') {
                        throw new ConflictException('This payment attempt is complete. Reconciliation is required.');
                    }
                }
            }
            return $this->requireOrder($id);
        });
        if ($notifyShipping) {
            try {
                $this->sendShippingStatusEmail($updated, $updated->customerName, $updated->email ?? '');
            } catch (\Throwable) {
                // A mail failure must not turn a committed transition into a failed request.
                ErrorLogger::logEvent('warning', 'Shipping notification failed after committed order update', null, ['order_id' => $id]);
            }
        }
        return $updated;
    }

    /** Canonical public quote used for both review comparison and intent hashes. */
    public static function canonicalQuote(array $quote): array
    {
        $items = $quote['items'] ?? null;
        if (!is_array($items) || $items === [] || count($items) > self::MAX_LINES_PER_ORDER) {
            throw new ValidationException(['expected_quote' => 'The reviewed quote must include its cart items.']);
        }
        $canonicalItems = [];
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item) || !self::isPositiveInteger($item['variant_id'] ?? null)
                || !self::isPositiveInteger($item['quantity'] ?? null)
                || (int) $item['quantity'] > self::MAX_QUANTITY_PER_LINE
                || !is_string($item['unit_price'] ?? null)) {
                throw new ValidationException(['expected_quote' => 'The reviewed quote contains an invalid item.']);
            }
            $id = (int) $item['variant_id'];
            if (isset($seen[$id])) {
                throw new ValidationException(['expected_quote' => 'The reviewed quote contains duplicate items.']);
            }
            $seen[$id] = true;
            $canonicalItems[] = ['variant_id' => $id, 'quantity' => (int) $item['quantity'],
                'unit_price' => self::moneyFromCents(self::moneyInCents($item['unit_price']))];
        }
        usort($canonicalItems, static fn (array $a, array $b): int => $a['variant_id'] <=> $b['variant_id']);
        $canonical = ['items' => $canonicalItems];
        foreach (['subtotal_amount', 'discount_amount', 'shipping_cost', 'total_amount'] as $field) {
            if (!is_string($quote[$field] ?? null)) {
                throw new ValidationException(['expected_quote' => 'The reviewed quote must contain decimal-string totals.']);
            }
            $canonical[$field] = self::moneyFromCents(self::moneyInCents($quote[$field]));
        }
        if (!array_key_exists('coupon_code', $quote)
            || ($quote['coupon_code'] !== null && !is_string($quote['coupon_code']))) {
            throw new ValidationException(['expected_quote' => 'The reviewed quote must include its coupon code or null.']);
        }
        $code = $quote['coupon_code'] === null ? '' : strtoupper(trim($quote['coupon_code']));
        $canonical['coupon_code'] = $code === '' ? null : $code;
        return $canonical;
    }

    /** @return array{lines: array, items: array, subtotal_cents: int} */
    private function resolveCheckoutLines(array $normalized, array $rows): array
    {
        $resolved = [];
        $items = [];
        $subtotal = 0;
        foreach ($normalized as $line) {
            $row = $rows[$line['variant_id']] ?? null;
            if ($row === null || (int) $row['is_active'] !== 1) {
                throw new ConflictException('A cart item is no longer available. Please review your cart.');
            }
            if ((int) $row['stock_quantity'] < $line['quantity']) {
                throw new ConflictException('Not enough stock for a cart item. Please adjust the quantity.');
            }
            $cents = self::moneyInCents($this->effectiveUnitPrice($row));
            $price = self::moneyFromCents($cents);
            $subtotal += $cents * $line['quantity'];
            $item = ['variant_id' => $line['variant_id'], 'quantity' => $line['quantity'], 'unit_price' => $price];
            $items[] = $item;
            $resolved[] = $item + ['product_name' => (string) $row['product_name']];
        }
        usort($items, static fn (array $a, array $b): int => $a['variant_id'] <=> $b['variant_id']);
        return ['lines' => $resolved, 'items' => $items, 'subtotal_cents' => $subtotal];
    }

    private function resolveCheckoutCoupon(?string $code, bool $forUpdate = false): ?Coupon
    {
        if ($code === null) {
            return null;
        }
        $coupon = $forUpdate ? $this->coupons->findValidByCodeForUpdate($code) : $this->coupons->findValidByCode($code);
        if ($coupon === null) {
            throw new ValidationException(['coupon_code' => 'This coupon is invalid or has expired.']);
        }
        return $coupon;
    }

    private function quoteForResolvedLines(array $resolved, ?Coupon $coupon, ?array $checkoutSettings = null): array
    {
        $subtotal = $resolved['subtotal_cents'];
        $discount = $coupon === null ? 0 : CouponService::calculateDiscountCents($coupon, $subtotal);
        return ['items' => $resolved['items']]
            + $this->totalsPayload($subtotal, $discount, $coupon, $checkoutSettings)
            + ['coupon_code' => $coupon?->code];
    }

    private static function moneyInCents(string $value): int
    {
        if (preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/D', $value, $parts) !== 1) {
            throw new ValidationException(['expected_quote' => 'Amounts must be non-negative decimal strings with at most two decimal places.']);
        }
        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    private static function moneyFromCents(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Max units per cart line — prevents abuse while covering real bulk buys. */
    public const MAX_QUANTITY_PER_LINE = 20;

    /** Max distinct lines per order — bounds transaction size. */
    public const MAX_LINES_PER_ORDER = 50;

    /**
     * Normalizes + validates a raw items payload into clean lines.
     *
     * Strict integer rules: variant_id and quantity must be positive
     * integers (int type or digit-only string). Decimals (2.5, "2.0"),
     * floats, malformed ids ("abc", "1.5", null) are rejected — (int)
     * casting would silently truncate them. Duplicate variant lines are
     * rejected (merge client-side instead). Quantities are capped at
     * MAX_QUANTITY_PER_LINE; line count at MAX_LINES_PER_ORDER.
     *
     * @param array<int, mixed> $lines Raw lines.
     *
     * @return array<int, array{variant_id: int, quantity: int, unit_price: string|null}>
     *
     * @throws ValidationException On malformed lines.
     */
    private function normalizeLines(array $lines): array
    {
        if ($lines === []) {
            throw new ValidationException(['items' => 'At least one cart line is required.']);
        }
        if (count($lines) > self::MAX_LINES_PER_ORDER) {
            throw new ValidationException(['items' => 'Too many cart lines (max ' . self::MAX_LINES_PER_ORDER . ').']);
        }

        $normalized = [];
        $seenVariantIds = [];
        foreach ($lines as $i => $line) {
            if (!is_array($line)) {
                throw new ValidationException(["items.{$i}" => 'Each cart line must be an object.']);
            }

            $variantId = $line['variant_id'] ?? null;
            $quantity  = $line['quantity'] ?? null;

            if (!self::isPositiveInteger($variantId)) {
                throw new ValidationException(["items.{$i}.variant_id" => 'Variant id must be a positive integer.']);
            }
            if (!self::isPositiveInteger($quantity) || (int) $quantity < 1 || (int) $quantity > self::MAX_QUANTITY_PER_LINE) {
                throw new ValidationException(["items.{$i}.quantity" => 'Quantity must be an integer between 1 and ' . self::MAX_QUANTITY_PER_LINE . '.']);
            }

            $variantIdInt = (int) $variantId;
            if (isset($seenVariantIds[$variantIdInt])) {
                throw new ValidationException(["items.{$i}.variant_id" => 'Duplicate cart line for this variant. Merge quantities instead.']);
            }
            $seenVariantIds[$variantIdInt] = true;

            $clientPrice = $line['unit_price'] ?? null;
            if ($clientPrice !== null && $clientPrice !== '' && !is_numeric($clientPrice)) {
                throw new ValidationException(["items.{$i}.unit_price" => 'Unit price must be a number.']);
            }

            $normalized[] = [
                'variant_id'  => $variantIdInt,
                'quantity'    => (int) $quantity,
                'unit_price'  => $clientPrice === null || $clientPrice === '' ? null : (string) $clientPrice,
            ];
        }

        return $normalized;
    }

    /**
     * Strict positive-integer check: int > 0 or digit-only string ("3").
     * Rejects floats, decimal strings ("2.5", "2.0"), bools, null, arrays.
     */
    public static function isPositiveInteger(mixed $value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }
        if (is_string($value) && $value !== '' && ctype_digit($value)) {
            // Reject leading zeros that hide decimals? "007" is fine as 7.
            return (int) $value > 0;
        }
        return false;
    }

    /**
     * Authoritative shipping in cents from settings (never client-supplied).
     *
     * Rules (documented in docs/decisions/2026-10-03-shipping-and-inventory-policy.md):
     * - shipping_cost setting (MAD, default 0 when missing/invalid).
     * - free_shipping_threshold setting (MAD, 0/disabled = never free).
     * - If threshold > 0 and subtotal >= threshold → free (0).
     * - Otherwise charge shipping_cost. Regions are informational on
     *   /shipping until per-region rates are defined by the owner (single
     *   flat rate today, configurable via admin settings).
     */
    public function calculateShippingCents(int $subtotalCents, ?array $checkoutSettings = null): int
    {
        $checkoutSettings ??= $this->settings->getMultiple(['shipping_cost', 'free_shipping_threshold']);
        $costRaw = $checkoutSettings['shipping_cost'] ?? '0';
        $thresholdRaw = $checkoutSettings['free_shipping_threshold'] ?? '0';
        $cost = is_string($costRaw) && preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $costRaw) === 1
            ? self::moneyInCents($costRaw) : 0;
        $threshold = is_string($thresholdRaw) && preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $thresholdRaw) === 1
            ? self::moneyInCents($thresholdRaw) : 0;
        if ($threshold > 0 && $subtotalCents >= $threshold) {
            return 0;
        }
        return $cost;
    }

    /**
     * Public preview for cart/checkout totals (no persistence).
     *
     * @return array{subtotal: string, shipping: string, total: string}
     */
    public function previewTotals(int $subtotalCents): array
    {
        $shippingCents = $this->calculateShippingCents($subtotalCents);
        return [
            'subtotal' => number_format($subtotalCents / 100, 2, '.', ''),
            'shipping' => number_format($shippingCents / 100, 2, '.', ''),
            'total' => number_format(($subtotalCents + $shippingCents) / 100, 2, '.', ''),
        ];
    }

    /**
     * Normalizes an optional coupon code: trims whitespace and treats an
     * empty string as "no coupon".
     */
    private function normalizeCouponCode(?string $couponCode): ?string
    {
        if ($couponCode === null) {
            return null;
        }
        $code = strtoupper(trim($couponCode));
        return $code === '' ? null : $code;
    }

    /**
     * Builds the authoritative money breakdown from a merchandise subtotal
     * and an already-validated discount. Shipping is always based on the
     * pre-discount subtotal; the total can never go below shipping.
     *
     * @return array{subtotal_amount: string, discount_amount: string,
     *               shipping_cost: string, total_amount: string,
     *               coupon: array<string, mixed>|null}
     */
    private function totalsPayload(int $subtotalCents, int $discountCents, ?Coupon $coupon, ?array $checkoutSettings = null): array
    {
        $shippingCents = $this->calculateShippingCents($subtotalCents, $checkoutSettings);
        $discountCents = max(0, min($discountCents, $subtotalCents));
        $totalCents = max(0, $subtotalCents - $discountCents + $shippingCents);
        if ($subtotalCents > 9999999999 || $totalCents > 9999999999 || $shippingCents > 9999999999) {
            throw new ValidationException(['items' => 'The order amount exceeds the supported maximum.']);
        }

        return [
            'subtotal_amount' => self::moneyFromCents($subtotalCents),
            'discount_amount' => self::moneyFromCents($discountCents),
            'shipping_cost'   => self::moneyFromCents($shippingCents),
            'total_amount'    => self::moneyFromCents($totalCents),
            'coupon'          => $coupon?->toArray(),
        ];
    }

    /** Repairs a terminal unpaid release, never an active or fulfilled order. */
    public function releaseInventoryOnce(int $orderId): bool
    {
        $candidate = $this->requireOrder($orderId);
        if ($candidate->paymentStatus === 'paid' || in_array($candidate->status, ['shipped', 'delivered'], true)
            || ($candidate->status !== 'cancelled' && $candidate->paymentStatus !== 'failed')) {
            throw new ConflictException('Only cancelled or failed unpaid inventory can be released.');
        }
        $releaseProof = $this->prepareStripeInventoryRelease($orderId);
        return $this->withLockedOrder($orderId, function (Order $locked) use ($releaseProof): bool {
            if ($locked->paymentStatus === 'paid' || in_array($locked->status, ['shipped', 'delivered'], true)) {
                throw new ConflictException('Paid or fulfilled inventory cannot be released.');
            }
            if ($locked->status !== 'cancelled' && $locked->paymentStatus !== 'failed') {
                throw new ConflictException('Cancel or fail the order before releasing its inventory.');
            }
            return $this->releaseLockedInventory($locked, [], $releaseProof);
        });
    }

    /**
     * Restores stock for every line of an order (inventory policy).
     *
     * Idempotent wrapper around releaseInventoryOnce(): safe to call from
     * any release path (failed card callback, customer/admin cancellation,
     * expiry of stale card-pending orders) — repeats are no-ops.
     */
    public function restoreStockForOrder(int $orderId): void
    {
        $this->releaseInventoryOnce($orderId);
    }

    /** Cancels fulfillment independently from the once-only inventory claim. */
    public function cancelOrder(int $orderId): Order
    {
        $candidate = $this->requireOrder($orderId);
        if ($candidate->status === 'cancelled') {
            return $this->withLockedOrder($orderId, fn (Order $locked): Order => $this->requireOrder($locked->id));
        }
        OrderTransitionPolicy::assertAllowed($candidate, 'cancelled', $candidate->paymentStatus);
        $releaseProof = $this->prepareStripeInventoryRelease($orderId);
        return $this->withLockedOrder($orderId, function (Order $locked) use ($orderId, $releaseProof): Order {
            OrderTransitionPolicy::assertAllowed($locked, 'cancelled', $locked->paymentStatus);
            $this->releaseLockedInventory($locked, ['status' => 'cancelled'], $releaseProof);
            if ($locked->paymentMethod === 'card') {
                $attempt = $this->paymentAttempts->latestForOrder($orderId);
                if ($attempt !== null && $attempt['status'] === 'pending') {
                    $this->paymentAttempts->complete((int) $attempt['id'], 'cancelled');
                }
            }
            return $this->requireOrder($orderId);
        });
    }

    /** Compatibility wrapper; verified callbacks must supply their reference. */
    public function markCardPaymentFailed(int $orderId, ?string $reference = null): Order
    {
        $attempt = $reference === null ? $this->paymentAttempts->latestForOrder($orderId, false) : null;
        $reference ??= $attempt['reference'] ?? null;
        if ($reference === null) {
            throw new ConflictException('Start a payment attempt before recording its result.');
        }
        return $this->applyCardPaymentResult($orderId, $reference, 'failed');
    }

    /** Compatibility wrapper; verified callbacks must supply their reference. */
    public function markCardPaymentPaid(int $orderId, ?string $reference = null): Order
    {
        $attempt = $reference === null ? $this->paymentAttempts->latestForOrder($orderId, false) : null;
        $reference ??= $attempt['reference'] ?? null;
        if ($reference === null) {
            throw new ConflictException('Start a payment attempt before recording its result.');
        }
        return $this->applyCardPaymentResult($orderId, $reference, 'paid');
    }

    /** Retry compatibility entry point; reservation and attempt are indivisible. */
    public function reacquireInventoryForRetry(int $orderId): bool
    {
        return $this->withLockedOrder($orderId, function (Order $locked) use ($orderId): bool {
            $released = $locked->inventoryReleasedAt !== null;
            $this->beginCardPaymentAttempt($orderId);
            return $released;
        });
    }

    /** Expires only a stale current reservation, using the database clock. */
    public function expireStaleCardOrder(int $orderId, int $olderThanMinutes): bool
    {
        // Advisory age/state checks avoid expiring a live remote session for
        // an order that will not qualify locally. Recheck under the lock.
        $candidate = $this->orders->findById($orderId);
        if ($candidate === null || $candidate->paymentMethod !== 'card'
            || $candidate->paymentStatus !== 'pending' || $candidate->status !== 'pending'
            || $candidate->inventoryReleasedAt !== null || !$this->orders->reservationIsStale($orderId, $olderThanMinutes)) {
            return false;
        }
        $releaseProof = $this->prepareStripeInventoryRelease($orderId);
        return $this->withLockedOrder($orderId, function (Order $locked) use ($orderId, $olderThanMinutes, $releaseProof): bool {
            if ($locked->paymentMethod !== 'card' || $locked->paymentStatus !== 'pending'
                || $locked->status !== 'pending' || $locked->inventoryReleasedAt !== null
                || !$this->orders->reservationIsStale($orderId, $olderThanMinutes)) {
                return false;
            }
            OrderTransitionPolicy::assertAllowed($locked, 'cancelled', 'failed');
            $this->releaseLockedInventory($locked, ['status' => 'cancelled', 'payment_status' => 'failed'], $releaseProof);
            $attempt = $this->paymentAttempts->latestForOrder($orderId);
            if ($attempt !== null && $attempt['status'] === 'pending') {
                $this->paymentAttempts->complete((int) $attempt['id'], 'expired');
            }
            return true;
        });
    }

    /** Expires an unconfirmed offline order without changing payment truth. */
    public function expireUnconfirmedOfflineOrder(int $orderId, int $olderThanHours): bool
    {
        if ($this->orders->findById($orderId) === null) {
            return false;
        }
        return $this->withLockedOrder($orderId, function (Order $locked) use ($orderId, $olderThanHours): bool {
            if (!in_array($locked->paymentMethod, ['cod', 'whatsapp'], true)
                || $locked->status !== 'pending' || $locked->paymentStatus !== 'pending'
                || $locked->inventoryReleasedAt !== null
                || !$this->orders->reservationIsStale($orderId, max(1, $olderThanHours) * 60)) {
                return false;
            }
            OrderTransitionPolicy::assertAllowed($locked, 'cancelled', 'pending');
            $this->releaseLockedInventory($locked, ['status' => 'cancelled']);
            return true;
        });
    }

    /**
     * Starts or reuses a persisted attempt while holding the order lock.
     * A retry's inventory, pending state and new reference commit together.
     *
     * @return array<string, mixed> Persisted payment_attempts row.
     */
    public function beginCardPaymentAttempt(int $orderId): array
    {
        return $this->withLockedOrder($orderId, function (Order $locked) use ($orderId): array {
            if ($this->orders->hasPaymentReconciliation($orderId)) {
                throw new ConflictException('This payment requires manual reconciliation. Please contact support.');
            }
            if ($locked->paymentMethod !== 'card' || $locked->status !== 'pending'
                || !in_array($locked->paymentStatus, ['pending', 'failed'], true)) {
                throw new ConflictException('This order cannot start a card payment. Please place a new order.');
            }
            $latest = $this->paymentAttempts->latestForOrder($orderId);
            if ($locked->paymentStatus === 'pending') {
                if ($locked->inventoryReleasedAt !== null) {
                    throw new ConflictException('This reservation was released. Reconciliation is required.');
                }
                if ($latest !== null) {
                    $this->assertAttemptMatchesOrder($locked, $latest);
                    if ($latest['status'] !== 'pending') {
                        throw new ConflictException('The latest payment attempt is already complete.');
                    }
                    $this->orders->enablePaymentTracking($orderId);
                    return $latest;
                }
            } else {
                if ($latest !== null && $latest['status'] === 'paid') {
                    throw new ConflictException('This payment was already paid. Reconciliation is required.');
                }
                // Failed legacy rows without a release marker still hold their
                // original reservation, so they must not decrement it again.
                if ($locked->inventoryReleasedAt !== null) {
                    $items = $this->orders->itemsForOrder($orderId);
                    usort($items, static fn (array $a, array $b): int => (int) $a['product_variant_id'] <=> (int) $b['product_variant_id']);
                    foreach ($items as $item) {
                        if (!$this->orders->decrementStock((int) $item['product_variant_id'], (int) $item['quantity'])) {
                            throw new ConflictException('Some items just sold out. Please place a new order.');
                        }
                    }
                    if (!$this->orders->clearInventoryRelease($orderId)) {
                        throw new ConflictException('The reservation could not be reopened.');
                    }
                }
                if ($latest !== null && $latest['status'] === 'pending') {
                    $this->paymentAttempts->complete((int) $latest['id'], 'failed');
                }
                $this->orders->updateStatus($orderId, ['payment_status' => 'pending']);
            }
            $attempt = $this->paymentAttempts->create($orderId, $locked->totalAmount);
            $this->orders->enablePaymentTracking($orderId);
            return $attempt;
        });
    }

    /**
     * Applies an already-verified provider result to its exact attempt.
     * Old same-result deliveries are acknowledged without changing a retry.
     */
    public function applyCardPaymentResult(int $orderId, string $reference, string $target, ?string $transactionId = null, ?array $verifiedSession = null, ?string $verifiedEventType = null): Order
    {
        if (!in_array($target, ['paid', 'failed'], true)) {
            throw new \InvalidArgumentException('Invalid card payment result.');
        }
        if (strlen($reference) > 80 || preg_match('/^LB-' . $orderId . '-\d+$/D', $reference) !== 1) {
            throw new ConflictException('The payment reference does not match this order.');
        }
        $releaseProof = null;
        if ($target === 'failed') {
            $candidate = $this->paymentAttempts->findByReference($reference, false);
            if ($candidate !== null && $candidate['status'] === 'pending' && ($candidate['provider'] ?? 'cmi') === 'stripe') {
                $current = $this->requireOrder($orderId);
                OrderTransitionPolicy::assertAllowed($current, $current->status, 'failed');
                $releaseProof = $this->prepareStripeInventoryRelease($orderId, $reference, $verifiedSession, $verifiedEventType);
            }
        }
        return $this->withLockedOrder($orderId, function (Order $locked) use ($orderId, $reference, $target, $transactionId, $releaseProof): Order {
            if ($locked->paymentMethod !== 'card') {
                throw new ConflictException('Order does not use card payment.');
            }
            $latest = $this->paymentAttempts->latestForOrder($orderId);
            $attempt = $this->paymentAttempts->findByReference($reference);
            $adoptedLegacy = false;
            if ($attempt === null) {
                // Migration-only bridge: existing orders may have been sent to
                // the provider before attempts were persisted. New orders and
                // any order with an attempt always require a known reference.
                if ($locked->paymentTrackingVersion !== 0 || $latest !== null) {
                    throw new ConflictException('Unknown payment attempt.');
                }
                $attempt = $this->paymentAttempts->createLegacy($orderId, $locked->totalAmount, $reference);
                $latest = $attempt;
                $adoptedLegacy = true;
                $this->orders->enablePaymentTracking($orderId);
            }
            $this->assertAttemptMatchesOrder($locked, $attempt);
            if (($attempt['provider'] ?? 'cmi') === 'stripe' && $target === 'paid'
                && ($locked->inventoryReleasedAt !== null || $locked->status === 'cancelled'
                    || !in_array($attempt['status'], ['pending', 'paid'], true)
                    || $latest === null || (int) $latest['id'] !== (int) $attempt['id'])) {
                // A verified bank payment is durable financial evidence even
                // when local fulfillment is terminal. Preserve inventory and
                // the terminal state; an operator must decide the refund.
                $this->paymentAttempts->markReconciliationRequired($reference, 'paid_after_release', $transactionId);
                return $this->requireOrder($orderId);
            }
            if ($attempt['status'] === $target) {
                $this->paymentAttempts->complete((int) $attempt['id'], $target, $transactionId);
                return $this->requireOrder($orderId);
            }
            if (in_array($attempt['status'], ['cancelled', 'expired'], true) && $target === 'failed') {
                // Preserve the local terminal reason, while recording a first
                // bank transaction reference and acknowledging late failure.
                $this->paymentAttempts->complete((int) $attempt['id'], (string) $attempt['status'], $transactionId);
                if ($latest !== null && (int) $latest['id'] === (int) $attempt['id']
                    && $locked->status === 'cancelled' && $locked->paymentStatus === 'pending') {
                    $this->orders->updateStatus($orderId, ['payment_status' => 'failed']);
                }
                return $this->requireOrder($orderId);
            }
            if ($attempt['status'] !== 'pending' || $latest === null
                || (int) $latest['id'] !== (int) $attempt['id']) {
                throw new ConflictException('This payment attempt is complete or superseded. Reconciliation may be required.');
            }
            if ($adoptedLegacy && $locked->paymentStatus === $target) {
                // Replays of pre-migration terminal results never restore or
                // reserve inventory: their earlier stock effects are history.
                $this->paymentAttempts->complete((int) $attempt['id'], $target, $transactionId);
                return $this->requireOrder($orderId);
            }
            OrderTransitionPolicy::assertAllowed($locked, $locked->status, $target);
            if ($target === 'failed') {
                $this->releaseLockedInventory($locked, ['payment_status' => 'failed'], $releaseProof);
            } else {
                $this->orders->updateStatus($orderId, ['payment_status' => 'paid']);
            }
            $this->paymentAttempts->complete((int) $attempt['id'], $target, $transactionId);
            return $this->requireOrder($orderId);
        });
    }

    /** @param array<string, mixed> $attempt */
    private function assertAttemptMatchesOrder(Order $order, array $attempt): void
    {
        if ((int) $attempt['order_id'] !== $order->id
            || (string) $attempt['amount'] !== $order->totalAmount
            || (string) $attempt['currency'] !== (($attempt['provider'] ?? 'cmi') === 'stripe' ? 'mad' : '504')) {
            throw new ConflictException('Payment attempt details do not match the order.');
        }
    }

    /**
     * Obtains remote closure evidence before acquiring any order row lock.
     * Only already-verified terminal webhook evidence bypasses the API.
     *
     * @return array{reference: string, provider_reference: string, amount: string}|null
     */
    private function prepareStripeInventoryRelease(int $orderId, ?string $reference = null, ?array $verifiedSession = null, ?string $verifiedEventType = null): ?array
    {
        if ($this->orders->hasPaymentReconciliation($orderId)) {
            throw new ConflictException('This payment requires manual reconciliation before inventory can be released.');
        }
        $attempt = $reference === null ? $this->paymentAttempts->latestForOrder($orderId, false)
            : $this->paymentAttempts->findByReference($reference, false);
        if ($attempt === null || ($attempt['provider'] ?? 'cmi') !== 'stripe') {
            return null;
        }
        $order = $this->requireOrder($orderId);
        $this->assertAttemptMatchesOrder($order, $attempt);
        if ($order->paymentStatus === 'paid') {
            throw new ConflictException('Paid orders cannot release inventory. Process a refund separately.');
        }
        if ($verifiedSession === null && Database::get()->inTransaction()) {
            throw new ConflictException('Stripe reservation checks must run outside a database transaction.');
        }
        try {
            $sessionId = $attempt['provider_reference'] ?? null;
            if ($verifiedSession !== null) {
                $session = $verifiedSession;
            } elseif ($sessionId === null || $sessionId === '') {
                // A network timeout may have created a remote session before
                // its local binding committed. The original idempotency key
                // recovers that same session without creating a second intent.
                $session = $this->stripe->createCheckoutSession($order, $attempt);
                $this->stripe->validateSession($session, $order, $attempt);
                $this->paymentAttempts->bindProviderReference(
                    (string) $attempt['reference'], (string) $session['id'],
                    isset($session['expires_at']) && is_int($session['expires_at']) ? $session['expires_at'] : null
                );
                $attempt = $this->paymentAttempts->findByReference((string) $attempt['reference'], false)
                    ?? throw new \RuntimeException('Payment attempt disappeared.');
            } else {
                $session = $this->stripe->retrieveCheckoutSession((string) $sessionId);
            }
            $this->stripe->validateSession($session, $order, $attempt);
        } catch (\Throwable $e) {
            throw new ConflictException('Payment availability could not be confirmed. Inventory remains reserved; please retry.', 0, $e);
        }
        if ($this->stripeSessionIsPaid($session, $order)) {
            (new StripeSessionReconciler($this->stripe, $this))->reconcileVerifiedSession($session);
            throw new ConflictException('This order has been paid. Process a refund before cancelling.');
        }
        if (($session['status'] ?? null) === 'open' && $verifiedSession === null) {
            try {
                $session = $this->stripe->expireCheckoutSession((string) $session['id']);
            } catch (\Throwable) {
                // Completion can win the race with expiration. Retrieve its
                // authoritative outcome before deciding whether stock is safe.
                try {
                    $session = $this->stripe->retrieveCheckoutSession((string) $session['id']);
                } catch (\Throwable $e) {
                    throw new ConflictException('Payment closure could not be confirmed. Inventory remains reserved.', 0, $e);
                }
            }
            try {
                $this->stripe->validateSession($session, $order, $attempt);
            } catch (\Throwable $e) {
                throw new ConflictException('Payment closure could not be verified. Inventory remains reserved.', 0, $e);
            }
            if ($this->stripeSessionIsPaid($session, $order)) {
                (new StripeSessionReconciler($this->stripe, $this))->reconcileVerifiedSession($session);
                throw new ConflictException('This order has been paid. Process a refund before cancelling.');
            }
        }
        $closedFailure = $verifiedSession !== null
            && $verifiedEventType === 'checkout.session.async_payment_failed'
            && ($session['status'] ?? null) === 'complete'
            && ($session['payment_status'] ?? null) === 'unpaid';
        if (($session['status'] ?? null) !== 'expired' && !$closedFailure) {
            throw new ConflictException('Payment is still open or processing. Inventory remains reserved.');
        }
        return ['reference' => (string) $attempt['reference'],
            'provider_reference' => (string) $session['id'], 'amount' => $order->totalAmount];
    }

    private function stripeSessionIsPaid(array $session, Order $order): bool
    {
        return ($session['payment_status'] ?? null) === 'paid'
            || (($session['status'] ?? null) === 'complete'
                && ($session['payment_status'] ?? null) === 'no_payment_required'
                && StripePaymentService::amountInCents($order->totalAmount) === 0);
    }

    /** Releases stock once; status writes are independent of the claim. */
    private function releaseLockedInventory(Order $locked, array $fields, ?array $releaseProof = null): bool
    {
        if ($this->orders->hasPaymentReconciliation($locked->id)) {
            throw new ConflictException('This payment requires manual reconciliation before inventory can be released.');
        }
        if ($locked->paymentStatus === 'paid' || in_array($locked->status, ['shipped', 'delivered'], true)) {
            throw new ConflictException('Paid or fulfilled inventory cannot be released.');
        }
        $attempt = $locked->paymentMethod === 'card' ? $this->paymentAttempts->latestForOrder($locked->id) : null;
        if ($attempt !== null && ($attempt['provider'] ?? 'cmi') === 'stripe') {
            if ($releaseProof === null || $releaseProof['reference'] !== $attempt['reference']
                || $releaseProof['provider_reference'] !== ($attempt['provider_reference'] ?? null)
                || $releaseProof['amount'] !== $locked->totalAmount) {
                throw new ConflictException('Payment changed while its reservation was being checked. Please retry.');
            }
            if ((bool) ($attempt['reconciliation_required'] ?? false)) {
                throw new ConflictException('This payment requires manual reconciliation before inventory can be released.');
            }
        }
        if ($locked->inventoryReleasedAt !== null) {
            $this->orders->updateStatus($locked->id, $fields);
            return false;
        }
        if (!$this->orders->updateStatusAndRelease($locked->id, $fields)) {
            throw new ConflictException('The inventory release could not be claimed.');
        }
        $items = $this->orders->itemsForOrder($locked->id);
        usort($items, static fn (array $a, array $b): int => (int) $a['product_variant_id'] <=> (int) $b['product_variant_id']);
        foreach ($items as $item) {
            $this->orders->incrementStock((int) $item['product_variant_id'], (int) $item['quantity']);
        }
        return true;
    }

    /** @return mixed Result of the mutation while the order remains locked. */
    private function withLockedOrder(int $orderId, callable $operation): mixed
    {
        $pdo = Database::get();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $locked = $this->orders->findByIdForUpdate($orderId);
            if ($locked === null) {
                throw new ConflictException('Order not found.');
            }
            $result = $operation($locked);
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function requireOrder(int $orderId): Order
    {
        return $this->getOrder($orderId) ?? throw new ConflictException('Order not found.');
    }

    /**
     * Effective unit price for a variant row (joined with product).
     *
     * Rule: if the parent product has a valid sale_price (sale_price IS NOT NULL,
     * sale_price > 0, sale_price < base_price) that price applies to every
     * variant; variant.price is ignored in that case. This keeps the storefront
     * display, cart validation, and order total in sync.
     */
    private function effectiveUnitPrice(array $row): string
    {
        $salePrice = $row['sale_price'] ?? null;
        $basePrice = $row['base_price'] ?? null;
        if (
            $salePrice !== null && $salePrice !== ''
            && (float) $salePrice > 0
            && $basePrice !== null && $basePrice !== ''
            && (float) $salePrice < (float) $basePrice
        ) {
            return (string) $salePrice;
        }

        return $row['price'] ?? $row['base_price'];
    }

    /**
     * Whether two decimal price strings represent different amounts.
     */
    private static function pricesDiffer(string $authoritative, string $client): bool
    {
        return abs(((float) $authoritative) - ((float) $client)) > 0.004;
    }

    /**
     * Whether a payment method is disabled via `settings` (admin toggle).
     * Missing row defaults to enabled ("1") to keep fresh installs working.
     */
    private function isPaymentMethodDisabled(string $method): bool
    {
        $key = "payment_{$method}_enabled";
        if (!in_array($key, ['payment_cod_enabled', 'payment_whatsapp_enabled', 'payment_card_enabled'], true)) {
            return false;
        }
        try {
            $value = $this->settings->get($key);
        } catch (\Throwable) {
            return false;
        }
        return $value === '0';
    }

    /**
     * Sends order confirmation email (best-effort, never fails the order).
     *
     * @param Order  $order        The order object with items.
     * @param string $customerName Customer name for email.
     */
    private function sendOrderConfirmationEmail(Order $order, string $customerName): void
    {
        // Respect admin toggle (default enabled)
        try {
            if ($this->settings->get('notify_customer_order_confirmation') === '0') {
                return;
            }
        } catch (\Throwable) {
            // ignore settings read errors, proceed to send
        }

        // Get email from order (now required for all orders)
        $email = $order->email ?? null;

        // Fallback to user email if order email is missing (backward compatibility)
        if (($email === null || $email === '') && $order->userId !== null) {
            $userRepo = new \App\Repositories\UserRepository();
            $user = $userRepo->findById($order->userId);
            if ($user !== null) {
                $email = $user->email;
            }
        }

        // If still no email available, skip silently
        if ($email === null || $email === '') {
            return;
        }

        try {
            $this->email->sendOrderConfirmation($email, $customerName, $order->toArray());
        } catch (\RuntimeException $e) {
            // Log failure but don't throw — order placement already succeeded.
            // Only the order id is logged, never the recipient address.
            ErrorLogger::logEvent('warning', 'Order confirmation email delivery failed', null, [
                'order_id' => $order->id,
            ]);
        }
    }

    /**
     * Sends shipping status update email (best-effort).
     *
     * @param Order  $order        The order object.
     * @param string $customerName Customer name.
     * @param string $email        Customer email.
     */
    private function sendShippingStatusEmail(Order $order, string $customerName, string $email): void
    {
        try {
            if ($this->settings->get('notify_customer_shipping_update') === '0') {
                return;
            }
        } catch (\Throwable) {
            // ignore
        }
        if ($email === '' && $order->userId !== null) {
            $user = (new \App\Repositories\UserRepository())->findById($order->userId);
            $email = $user?->email ?? '';
        }
        if ($email === '') {
            return;
        }

        // Only send for meaningful status changes
        if (!in_array($order->status, ['processing', 'shipped', 'delivered'], true)) {
            return;
        }

        try {
            if ($this->shippingNotification !== null) {
                ($this->shippingNotification)($order, $email);
            } else {
                $this->email->sendShippingStatusUpdate($email, $customerName, $order->toArray());
            }
        } catch (\RuntimeException $e) {
            ErrorLogger::logEvent('warning', 'Shipping status email delivery failed', null, [
                'order_id' => $order->id,
            ]);
        }
    }
}
