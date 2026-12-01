<?php

namespace App\Services;

use App\Core\Env;
use App\Core\ErrorLogger;
use App\Models\Order;
use App\Models\User;
use App\Repositories\NotificationOutboxRepository;
use App\Repositories\OrderRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\UserRepository;

/**
 * Notification policy and delivery dispatch.
 *
 * Two distinct responsibilities shared by the request path and the CLI worker:
 *
 * 1. Enqueue: called inside the transaction that owns the change. It performs
 *    policy checks (admin/customer toggles, recipient availability) and writes
 *    rows only. It never performs network I/O.
 * 2. Deliver: called by the worker outside any transaction. It rechecks the
 *    toggle and recipient, resolves current aggregate data, and hands the
 *    message to EmailService with a stable idempotency key.
 *
 * Low-stock alerts are aggregated per order instead of one message per line.
 * Password-reset payloads are encrypted by NotificationSecretBox; only a
 * ciphertext envelope is stored, never the raw token or recipient address.
 */
final class NotificationService
{
    public const EVENT_ORDER_CONFIRMATION = 'checkout.customer_confirmation';
    public const EVENT_ADMIN_NEW_ORDER = 'checkout.admin_new_order';
    public const EVENT_ADMIN_LOW_STOCK = 'checkout.admin_low_stock';
    public const EVENT_PASSWORD_RESET = 'auth.password_reset';

    /** Checkout messages older than this are no longer useful. */
    private const CHECKOUT_EVENT_TTL_SECONDS = 2592000; // 30 days

    private const CUSTOMER_TOGGLE = 'notify_customer_order_confirmation';
    private const ADMIN_ORDER_TOGGLE = 'notify_admin_new_order';
    private const ADMIN_LOW_STOCK_TOGGLE = 'notify_admin_low_stock';

    private EmailService $email;
    private SettingsRepository $settings;
    private NotificationOutboxRepository $outbox;
    private NotificationSecretBox $secretBox;
    private OrderRepository $orders;
    private UserRepository $users;

    public function __construct(
        ?EmailService $email = null,
        ?SettingsRepository $settings = null,
        ?NotificationOutboxRepository $outbox = null,
        ?NotificationSecretBox $secretBox = null,
        ?OrderRepository $orders = null,
        ?UserRepository $users = null
    ) {
        $this->email = $email ?? new EmailService();
        $this->settings = $settings ?? new SettingsRepository();
        $this->outbox = $outbox ?? new NotificationOutboxRepository();
        $this->secretBox = $secretBox ?? new NotificationSecretBox();
        $this->orders = $orders ?? new OrderRepository();
        $this->users = $users ?? new UserRepository();
    }

    /**
     * Persists checkout notification intent in the caller's order transaction.
     *
     * @param array<int, array{product_name: string, size: string, color: string, stock: int}> $lowStockLines
     */
    public function enqueueCheckoutNotifications(Order $order, array $lowStockLines): void
    {
        $availableAt = gmdate('Y-m-d H:i:s');
        $expiresAt = gmdate('Y-m-d H:i:s', time() + self::CHECKOUT_EVENT_TTL_SECONDS);

        if ($this->notificationEnabled(self::CUSTOMER_TOGGLE)
            && $order->email !== null && trim($order->email) !== '') {
            $this->outbox->enqueue([
                'dedupe_key' => $this->dedupeKey(self::EVENT_ORDER_CONFIRMATION, $order->id),
                'event_type' => self::EVENT_ORDER_CONFIRMATION,
                'aggregate_type' => 'order',
                'aggregate_id' => $order->id,
                'payload' => $this->json(['order_id' => $order->id]),
                'available_at' => $availableAt,
                'expires_at' => $expiresAt,
            ]);
        }

        if ($this->notificationEnabled(self::ADMIN_ORDER_TOGGLE)) {
            $this->outbox->enqueue([
                'dedupe_key' => $this->dedupeKey(self::EVENT_ADMIN_NEW_ORDER, $order->id),
                'event_type' => self::EVENT_ADMIN_NEW_ORDER,
                'aggregate_type' => 'order',
                'aggregate_id' => $order->id,
                'payload' => $this->json(['order_id' => $order->id]),
                'available_at' => $availableAt,
                'expires_at' => $expiresAt,
            ]);
        }

        if ($lowStockLines !== [] && $this->notificationEnabled(self::ADMIN_LOW_STOCK_TOGGLE)) {
            $lines = [];
            foreach ($lowStockLines as $line) {
                $lines[] = [
                    'product_name' => (string) ($line['product_name'] ?? ''),
                    'size' => (string) ($line['size'] ?? ''),
                    'color' => (string) ($line['color'] ?? ''),
                    'stock' => (int) ($line['stock'] ?? 0),
                ];
            }
            $this->outbox->enqueue([
                'dedupe_key' => $this->dedupeKey(self::EVENT_ADMIN_LOW_STOCK, $order->id),
                'event_type' => self::EVENT_ADMIN_LOW_STOCK,
                'aggregate_type' => 'order',
                'aggregate_id' => $order->id,
                'payload' => $this->json(['order_id' => $order->id, 'lines' => $lines]),
                'available_at' => $availableAt,
                'expires_at' => $expiresAt,
            ]);
        }
    }

    /**
     * Encrypts and enqueues a reset link inside the token-replacement
     * transaction. The recipient and raw token exist only inside the
     * authenticated ciphertext.
     */
    public function enqueuePasswordReset(User $user, string $rawToken, string $expiresAt): void
    {
        $tokenHash = hash('sha256', $rawToken);
        $plaintext = $this->json([
            'user_id' => $user->id,
            'email' => $user->email,
            'name' => $user->name,
            'token' => $rawToken,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAt,
        ]);

        try {
            $secret = $this->secretBox->encrypt($plaintext);
        } catch (\Throwable $e) {
            // Never include even the exception message: it cannot contain the
            // token today, but the caller path must remain safe if that changes.
            throw new \RuntimeException('Password-reset notification could not be secured.');
        }

        $expiresAtUtc = gmdate('Y-m-d H:i:s', max(time() + 60, (int) strtotime($expiresAt)));

        $this->outbox->enqueue([
            'dedupe_key' => hash('sha256', 'notification:v1:' . self::EVENT_PASSWORD_RESET . ':' . $tokenHash),
            'event_type' => self::EVENT_PASSWORD_RESET,
            'aggregate_type' => 'user',
            'aggregate_id' => $user->id,
            'payload' => $this->json(['secret' => $secret]),
            'available_at' => gmdate('Y-m-d H:i:s'),
            'expires_at' => $expiresAtUtc,
        ]);
    }

    /**
     * Delivers one claimed outbox row.
     *
     * @param array<string, mixed> $row Outbox row including payload.
     *
     * @return string|null Null after a successful send, or a short suppression
     *         code when delivery is deliberately skipped.
     *
     * @throws EmailDeliveryException When the provider call failed. Retryable
     *         failures may be retried by the worker; permanent failures are
     *         dead-lettered.
     */
    public function deliver(array $row): ?string
    {
        $eventType = (string) ($row['event_type'] ?? '');
        $payload = $this->decodePayload($row['payload'] ?? null);
        $idempotencyKey = $this->idempotencyKey($row);

        return match ($eventType) {
            self::EVENT_ORDER_CONFIRMATION => $this->deliverOrderConfirmation($payload, $idempotencyKey),
            self::EVENT_ADMIN_NEW_ORDER => $this->deliverAdminNewOrder($payload, $idempotencyKey),
            self::EVENT_ADMIN_LOW_STOCK => $this->deliverAdminLowStock($payload, $idempotencyKey),
            self::EVENT_PASSWORD_RESET => $this->deliverPasswordReset($payload, $idempotencyKey),
            default => throw new EmailDeliveryException('unknown_event_type', false, false, 'Unknown notification type.'),
        };
    }

    /** Whether a supported notification toggle is enabled (missing = enabled). */
    public function notificationEnabled(string $key): bool
    {
        if (!in_array($key, [self::CUSTOMER_TOGGLE, self::ADMIN_ORDER_TOGGLE, self::ADMIN_LOW_STOCK_TOGGLE], true)) {
            return true;
        }
        try {
            return $this->settings->get($key) !== '0';
        } catch (\Throwable) {
            // A settings read failure must not suppress a committed order's
            // intent. The worker rechecks; failing open matches existing policy.
            return true;
        }
    }

    /** @param array<string, mixed> $payload */
    private function deliverOrderConfirmation(array $payload, string $idempotencyKey): ?string
    {
        if (!$this->notificationEnabled(self::CUSTOMER_TOGGLE)) {
            return 'toggle_disabled';
        }
        $order = $this->loadOrder($payload);
        if ($order === null) {
            return 'order_missing';
        }
        $email = $this->customerEmail($order);
        if ($email === null) {
            return 'recipient_missing';
        }

        $this->email->sendOrderConfirmation($email, $order->customerName, $order->toArray(), $idempotencyKey);

        return null;
    }

    /** @param array<string, mixed> $payload */
    private function deliverAdminNewOrder(array $payload, string $idempotencyKey): ?string
    {
        if (!$this->notificationEnabled(self::ADMIN_ORDER_TOGGLE)) {
            return 'toggle_disabled';
        }
        $order = $this->loadOrder($payload);
        if ($order === null) {
            return 'order_missing';
        }
        $adminEmail = $this->getAdminEmail();
        if ($adminEmail === null) {
            return 'recipient_missing';
        }

        $orderId = $order->id;
        $discountAmount = (float) $order->discountAmount;
        $discountLine = $discountAmount > 0
            ? 'Discount' . ($order->couponCode !== null && $order->couponCode !== '' ? " ({$order->couponCode})" : '')
                . ': -' . number_format($discountAmount, 2, '.', '') . " MAD\n"
            : '';
        $subject = "New Order #{$orderId} - Luce Bianca";
        $message = "A new order has been placed:\n\n"
            . "Order ID: #{$orderId}\n"
            . "Customer: {$order->customerName}\n"
            . "Total: {$order->totalAmount} MAD\n"
            . $discountLine
            . 'Payment Method: ' . $this->formatPaymentMethod($order->paymentMethod) . "\n\n"
            . 'View order details in the admin panel.';

        $this->email->sendAdminNotification($adminEmail, $subject, $message, $idempotencyKey);

        return null;
    }

    /** @param array<string, mixed> $payload */
    private function deliverAdminLowStock(array $payload, string $idempotencyKey): ?string
    {
        if (!$this->notificationEnabled(self::ADMIN_LOW_STOCK_TOGGLE)) {
            return 'toggle_disabled';
        }
        $orderId = $this->orderId($payload);
        if ($orderId === null) {
            throw new EmailDeliveryException('payload_invalid', false, false, 'Low-stock payload is invalid.');
        }
        $adminEmail = $this->getAdminEmail();
        if ($adminEmail === null) {
            return 'recipient_missing';
        }

        $lines = $payload['lines'] ?? null;
        if (!is_array($lines) || $lines === []) {
            return 'payload_empty';
        }
        $normalized = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                throw new EmailDeliveryException('payload_invalid', false, false, 'Low-stock line is invalid.');
            }
            $stock = $line['stock'] ?? null;
            if (!is_int($stock) && !(is_string($stock) && ctype_digit($stock))) {
                throw new EmailDeliveryException('payload_invalid', false, false, 'Low-stock line is invalid.');
            }
            $normalized[] = [
                'product_name' => (string) ($line['product_name'] ?? ''),
                'size' => (string) ($line['size'] ?? ''),
                'color' => (string) ($line['color'] ?? ''),
                'stock' => (int) $stock,
            ];
        }

        $this->email->sendLowStockSummary($adminEmail, $orderId, $normalized, $idempotencyKey);

        return null;
    }

    /** @param array<string, mixed> $payload */
    private function deliverPasswordReset(array $payload, string $idempotencyKey): ?string
    {
        $secret = $payload['secret'] ?? null;
        if (!is_string($secret) || $secret === '') {
            throw new EmailDeliveryException('payload_invalid', false, false, 'Reset payload is invalid.');
        }
        try {
            $decoded = json_decode($this->secretBox->decrypt($secret), true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new EmailDeliveryException('payload_decrypt_failed', false, false, 'Reset payload could not be opened.');
        }
        if (!is_array($decoded)) {
            throw new EmailDeliveryException('payload_invalid', false, false, 'Reset payload is invalid.');
        }

        $userId = $decoded['user_id'] ?? null;
        $email = $decoded['email'] ?? null;
        $name = $decoded['name'] ?? null;
        $token = $decoded['token'] ?? null;
        $expiresAt = $decoded['expires_at'] ?? null;
        $tokenHash = $decoded['token_hash'] ?? null;
        if (!is_int($userId) || $userId < 1 || !is_string($email) || !is_string($name)
            || !is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1
            || !is_string($expiresAt) || !is_string($tokenHash)
            || !hash_equals(hash('sha256', $token), $tokenHash)) {
            throw new EmailDeliveryException('payload_invalid', false, false, 'Reset payload is invalid.');
        }

        $user = $this->users->findById($userId);
        if ($user === null) {
            return 'recipient_missing';
        }
        // A newer reset request, successful consumption, or credential change
        // invalidates this queued message even though its ciphertext is intact.
        if ($user->passwordResetHash === null
            || !hash_equals($user->passwordResetHash, $tokenHash)) {
            return 'reset_superseded';
        }
        if ($user->passwordResetExpiresAt === null || strtotime($user->passwordResetExpiresAt) <= time()
            || strtotime($expiresAt) <= time()) {
            return 'reset_expired';
        }

        $link = rtrim((string) Env::get('SITE_URL', 'http://localhost:3000'), '/')
            . '/reset-password?token=' . rawurlencode($token);
        $this->email->sendPasswordResetEmail($email, $name, $link, $idempotencyKey);

        return null;
    }

    /** @param array<string, mixed> $payload */
    private function loadOrder(array $payload): ?Order
    {
        $orderId = $this->orderId($payload);
        if ($orderId === null) {
            throw new EmailDeliveryException('payload_invalid', false, false, 'Notification order id is invalid.');
        }
        $order = $this->orders->findById($orderId);
        if ($order === null) {
            return null;
        }
        $order->items = $this->orders->itemsForOrder($orderId);

        return $order;
    }

    /** @param array<string, mixed> $payload */
    private function orderId(array $payload): ?int
    {
        $orderId = $payload['order_id'] ?? null;
        if (is_string($orderId) && ctype_digit($orderId)) {
            $orderId = (int) $orderId;
        }

        return is_int($orderId) && $orderId > 0 ? $orderId : null;
    }

    private function customerEmail(Order $order): ?string
    {
        $email = $order->email === null ? '' : trim($order->email);
        if ($email !== '') {
            return $email;
        }
        if ($order->userId !== null) {
            $email = trim((string) $this->users->findById($order->userId)?->email);
        }

        return $email === '' ? null : $email;
    }

    private function getAdminEmail(): ?string
    {
        $email = Env::get('ADMIN_EMAIL');
        if (is_string($email) && trim($email) !== '') {
            return trim($email);
        }
        try {
            $settingEmail = $this->settings->get('store_email') ?? $this->settings->get('admin_email');
            if (is_string($settingEmail) && trim($settingEmail) !== '') {
                return trim($settingEmail);
            }
        } catch (\Throwable) {
            // fall through
        }

        return null;
    }

    private function formatPaymentMethod(string $method): string
    {
        return match ($method) {
            'cod' => 'Cash on Delivery',
            'whatsapp' => 'Order via WhatsApp',
            'card' => 'Credit/Debit Card',
            default => ucfirst($method),
        };
    }

    /** Stable provider idempotency key: same outbox row always uses one key. */
    private function idempotencyKey(array $row): string
    {
        $dedupe = (string) ($row['dedupe_key'] ?? '');
        if (preg_match('/^[a-f0-9]{64}$/D', $dedupe) !== 1) {
            $dedupe = hash('sha256', (string) ($row['event_type'] ?? '') . ':' . (string) ($row['id'] ?? ''));
        }

        return 'lb_' . $dedupe;
    }

    /** @return array<string, mixed> */
    private function decodePayload(mixed $payload): array
    {
        if (!is_string($payload) || $payload === '') {
            throw new EmailDeliveryException('payload_missing', false, false, 'Notification payload is missing.');
        }
        try {
            $decoded = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new EmailDeliveryException('payload_invalid', false, false, 'Notification payload is invalid.');
        }
        if (!is_array($decoded)) {
            throw new EmailDeliveryException('payload_invalid', false, false, 'Notification payload is invalid.');
        }

        return $decoded;
    }

    private function dedupeKey(string $eventType, int $aggregateId): string
    {
        return hash('sha256', 'notification:v1:' . $eventType . ':' . $aggregateId);
    }

    /** @param array<string, mixed> $value */
    private function json(array $value): string
    {
        try {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('Notification payload could not be encoded.');
        }
    }

    /**
     * Called by the worker for unexpected failures that must still be visible
     * without logging exception text (which might echo provider responses).
     */
    public static function logDeliveryFailure(int $outboxId, string $eventType, string $errorCode, int $attempts): void
    {
        ErrorLogger::logEvent('warning', 'Notification delivery failed', null, [
            'outbox_id' => $outboxId,
            'event_type' => $eventType,
            'error_code' => $errorCode,
            'attempts' => $attempts,
        ]);
    }
}
