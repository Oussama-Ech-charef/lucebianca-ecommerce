<?php

namespace App\Services;

use App\Core\Env;

/**
 * EmailService — transactional email via the Resend REST API.
 *
 * Sends email notifications:
 * - Account verification (phase 16)
 * - Order confirmation (phase 3)
 * - Shipping status updates (phase 3)
 * - Admin notifications (phase 3)
 *
 * Delivering through Resend's HTTP API (POST /emails) keeps the
 * API dependency-free — no SDK, the same plain-PHP HTTP style as
 * GoogleOAuthService. No SMTP credentials are stored or handled here.
 *
 * Configuration (api/.env, both gitignored):
 *   RESEND_API_KEY    Resend API key (outbound permission).
 *   RESEND_FROM_EMAIL Sender address. Resend's free tier allows the shared
 *                     onboarding@resend.dev sender; it must be replaced with
 *                     a verified lucebianca.co address before launch.
 *
 * Failures throw EmailDeliveryException (a RuntimeException) so the caller
 * decides how to degrade: AuthService treats the verification email as
 * best-effort (a failed send never fails registration). Checkout and reset
 * messages are persisted as outbox intent; the CLI worker calls this service
 * and classifies retryable vs permanent failures. Shipping updates remain
 * best-effort after the admin action.
 */
final class EmailService
{
    private const RESEND_URL = 'https://api.resend.com/emails';

    /** @var (callable(array{url: string, headers: list<string>, content: string}): array{status: int, body: string|false})|null */
    private $httpTransport;

    /**
     * @param callable|null $httpTransport Test seam. Production uses the real
     *        Resend HTTP request when this is null. The callable receives the
     *        fully built request (URL, headers, JSON body) and returns the
     *        status plus raw body, exactly like the real transport.
     */
    public function __construct(?callable $httpTransport = null)
    {
        $this->httpTransport = $httpTransport;
    }

    /**
     * Sends a verification email to a newly registered customer.
     *
     * @param string $to               Recipient email address.
     * @param string $name             Recipient display name.
     * @param string $verificationLink Absolute URL to /verify-email?token=…
     *
     * @throws \RuntimeException When Resend is unreachable or rejects the send.
     */
    public function sendVerificationEmail(string $to, string $name, string $verificationLink, ?string $idempotencyKey = null): void
    {
        $this->send(
            $to,
            'Confirm your Luce Bianca account',
            $this->verificationHtml($name, $verificationLink),
            $idempotencyKey
        );
    }

    /**
     * Sends a one-time password-reset email (1h expiry, single-use).
     *
     * @throws \RuntimeException When Resend is unreachable or rejects the send.
     */
    public function sendPasswordResetEmail(string $to, string $name, string $resetLink, ?string $idempotencyKey = null): void
    {
        $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $safeLink = htmlspecialchars($resetLink, ENT_QUOTES, 'UTF-8');
        $html = <<<HTML
<!doctype html>
<html>
<body style="margin:0;padding:0;background:#fafafa;font-family:Arial,Helvetica,sans-serif;color:#171717;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fafafa;padding:32px 16px;">
    <tr><td align="center">
      <table role="presentation" cellpadding="0" cellspacing="0" style="max-width:480px;width:100%;background:#ffffff;border:1px solid #e5e5e5;border-radius:12px;padding:32px;">
        <tr><td style="font-family:Georgia,'Times New Roman',serif;font-size:24px;color:#171717;padding-bottom:16px;">Luce Bianca</td></tr>
        <tr><td style="font-size:14px;line-height:1.6;color:#404040;">Hi $safeName,<br/><br/>We received a request to reset your password. Click below to choose a new one. This link expires in 1 hour and can only be used once.</td></tr>
        <tr><td style="padding:24px 0;"><a href="$safeLink" style="display:inline-block;background:#171717;color:#ffffff;font-size:14px;font-weight:600;text-decoration:none;padding:12px 24px;border-radius:8px;">Reset my password</a></td></tr>
        <tr><td style="font-size:12px;line-height:1.6;color:#737373;">If you did not request this, ignore this email — your password stays unchanged.<br/><br/>If the button does not work, copy this link:<br/><span style="color:#404040;">$safeLink</span></td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;
        $this->send($to, 'Reset your Luce Bianca password', $html, $idempotencyKey);
    }

    /**
     * Sends the newsletter welcome / confirm email with a signed unsubscribe link.
     *
     * @throws \RuntimeException When Resend is unreachable or rejects the send.
     */
    public function sendNewsletterWelcome(string $to, string $unsubscribeLink): void
    {
        $safeLink = htmlspecialchars($unsubscribeLink, ENT_QUOTES, 'UTF-8');
        $safeTo = htmlspecialchars($to, ENT_QUOTES, 'UTF-8');
        $html = <<<HTML
<!doctype html>
<html>
<body style="margin:0;padding:0;background:#fafafa;font-family:Arial,Helvetica,sans-serif;color:#171717;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fafafa;padding:32px 16px;">
    <tr><td align="center">
      <table role="presentation" cellpadding="0" cellspacing="0" style="max-width:480px;width:100%;background:#ffffff;border:1px solid #e5e5e5;border-radius:12px;padding:32px;">
        <tr><td style="font-family:Georgia,'Times New Roman',serif;font-size:24px;padding-bottom:16px;">Luce Bianca</td></tr>
        <tr><td style="font-size:14px;line-height:1.6;color:#404040;">Thanks for subscribing ($safeTo). You will receive offers and new arrivals.<br/><br/><a href="$safeLink">Unsubscribe</a> at any time (signed link, single-purpose).</td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;
        $this->send($to, 'Welcome to Luce Bianca newsletter', $html);
    }

    /**
     * Sends an order confirmation email to the customer.
     *
     * @param string $to           Customer email address.
     * @param string $customerName Customer name.
     * @param array  $orderData    Order details (id, total_amount, items, etc.)
     *
     * @throws \RuntimeException When Resend is unreachable or rejects the send.
     */
    public function sendOrderConfirmation(string $to, string $customerName, array $orderData, ?string $idempotencyKey = null): void
    {
        $this->send(
            $to,
            'Order Confirmation #' . $orderData['id'] . ' - Luce Bianca',
            $this->orderConfirmationHtml($customerName, $orderData),
            $idempotencyKey
        );
    }

    /**
     * Sends a shipping status update email to the customer.
     *
     * @param string $to           Customer email address.
     * @param string $customerName Customer name.
     * @param array  $orderData    Order details (id, status, etc.)
     *
     * @throws \RuntimeException When Resend is unreachable or rejects the send.
     */
    public function sendShippingStatusUpdate(string $to, string $customerName, array $orderData): void
    {
        $status = $orderData['status'] ?? 'processing';
        $subject = match ($status) {
            'processing' => 'Your order is being prepared',
            'shipped' => 'Your order has been shipped',
            'delivered' => 'Your order has been delivered',
            default => 'Order status update',
        };

        $this->send(
            $to,
            $subject . ' - Order #' . $orderData['id'],
            $this->shippingStatusHtml($customerName, $orderData)
        );
    }

    /**
     * Sends a notification email to admin.
     *
     * @param string $to      Admin email address.
     * @param string $subject Email subject.
     * @param string $message Email body (plain text or HTML).
     *
     * @throws \RuntimeException When Resend is unreachable or rejects the send.
     */
    public function sendAdminNotification(string $to, string $subject, string $message, ?string $idempotencyKey = null): void
    {
        $this->send($to, $subject, $this->adminNotificationHtml($subject, $message), $idempotencyKey);
    }

    /**
     * Sends one aggregated low-stock notification for an order.
     *
     * @param array<int, array{product_name: string, size: string, color: string, stock: int}> $lines
     */
    public function sendLowStockSummary(string $to, int $orderId, array $lines, ?string $idempotencyKey = null): void
    {
        $count = count($lines);
        $subject = "Low Stock Alert - Order #{$orderId}";
        $message = ($count === 1 ? 'Stock is running low for:' : "Stock is running low for {$count} variants after order #{$orderId}:")
            . "\n\n";
        foreach ($lines as $line) {
            $message .= 'Product: ' . $line['product_name'] . "\n"
                . 'Size: ' . $line['size'] . "\n"
                . 'Color: ' . $line['color'] . "\n"
                . 'Remaining: ' . $line['stock'] . " units\n\n";
        }
        $message .= 'Please restock soon to avoid running out.';

        $this->send($to, $subject, $this->adminNotificationHtml($subject, $message), $idempotencyKey);
    }

    /**
     * Sends a transactional email through Resend.
     *
     * @param string      $to             Recipient email address.
     * @param string      $subject        Email subject line.
     * @param string      $html           HTML body.
     * @param string|null $idempotencyKey Stable key for provider-side retry
     *                                    deduplication (Resend keeps it 24 h).
     *
     * @throws EmailDeliveryException When Resend is unreachable or rejects the send.
     */
    public function send(string $to, string $subject, string $html, ?string $idempotencyKey = null): void
    {
        $apiKey = (string) Env::get('RESEND_API_KEY', '');

        // The injected transport is an explicit test seam: callers that provide
        // it own the provider interaction, so a real API key is not required.
        // Production always leaves it null and must fail closed without a key.
        if ($this->httpTransport === null && $apiKey === '') {
            throw new EmailDeliveryException(
                'provider_not_configured',
                false,
                false,
                'RESEND_API_KEY is not configured.'
            );
        }

        if ($idempotencyKey !== null && preg_match('/^[A-Za-z0-9_]{1,256}$/D', $idempotencyKey) !== 1) {
            throw new \InvalidArgumentException('Invalid email idempotency key.');
        }

        $payload = json_encode([
            'from'    => (string) Env::get('RESEND_FROM_EMAIL', 'onboarding@resend.dev'),
            'to'      => [$to],
            'subject' => $subject,
            'html'    => $html,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($payload === false) {
            throw new EmailDeliveryException('payload_encode_failed', false, false, 'Could not encode the email payload.');
        }

        $headers = [
            "Authorization: Bearer $apiKey",
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }

        $request = ['url' => self::RESEND_URL, 'headers' => $headers, 'content' => $payload];
        $status = 0;
        $body = false;
        if ($this->httpTransport !== null) {
            $response = ($this->httpTransport)($request);
            if (!is_array($response) || !array_key_exists('status', $response)) {
                throw new \RuntimeException('Email transport returned an invalid response.');
            }
            $status = (int) $response['status'];
            $body = $response['body'] ?? false;
        } else {
            $context = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'timeout'       => 15,
                    'ignore_errors' => true,
                    'header'        => implode("\r\n", $headers),
                    'content'       => $payload,
                ],
            ]);

            $body = @file_get_contents(self::RESEND_URL, false, $context);

            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m) === 1) {
                    $status = (int) $m[1];
                }
            }
        }

        if ($status >= 200 && $status < 300) {
            return;
        }
        if ($status === 0 || $body === false) {
            throw new EmailDeliveryException('transport_unavailable', true, true, 'Email service is unreachable.');
        }
        if ($status === 408 || $status === 429) {
            throw new EmailDeliveryException('provider_throttled', true, false, 'Email service is temporarily unavailable.');
        }
        if ($status >= 500) {
            // The provider may have accepted the message before failing; the
            // stable idempotency key makes a retry safe within its 24 h window.
            throw new EmailDeliveryException('provider_unavailable', true, true, 'Email service is unavailable.');
        }
        if ($status === 409) {
            // Resend documents two 409 shapes: a permanent payload/key
            // mismatch and `concurrent_idempotent_requests`, which is safe to
            // retry. Retrying is the safer default for at-least-once delivery;
            // a genuinely mismatched request reaches the attempt ceiling.
            throw new EmailDeliveryException('idempotency_conflict', true, false, 'Email service reported an idempotency conflict.');
        }
        if ($status === 401 || $status === 403) {
            throw new EmailDeliveryException('provider_auth', false, false, 'Email service credentials were rejected.');
        }
        if ($status >= 400) {
            throw new EmailDeliveryException('provider_rejected', false, false, 'Email service rejected the message.');
        }
        throw new EmailDeliveryException('unexpected_status', true, false, 'Email service returned an unexpected response.');
    }

    /**
     * Small, self-contained HTML template for the verification email.
     * Inline styles only (no external assets) so it renders in any client.
     */
    private function verificationHtml(string $name, string $verificationLink): string
    {
        $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $safeLink = htmlspecialchars($verificationLink, ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!doctype html>
<html>
<body style="margin:0;padding:0;background:#fafafa;font-family:Arial,Helvetica,sans-serif;color:#171717;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fafafa;padding:32px 16px;">
    <tr>
      <td align="center">
        <table role="presentation" cellpadding="0" cellspacing="0" style="max-width:480px;width:100%;background:#ffffff;border:1px solid #e5e5e5;border-radius:12px;padding:32px;">
          <tr>
            <td style="font-family:Georgia,'Times New Roman',serif;font-size:24px;color:#171717;padding-bottom:16px;">
              Luce Bianca
            </td>
          </tr>
          <tr>
            <td style="font-size:14px;line-height:1.6;color:#404040;">
              Hi $safeName,<br/><br/>
              Thanks for creating an account. Please confirm your email address to finish signing up.
            </td>
          </tr>
          <tr>
            <td style="padding:24px 0;">
              <a href="$safeLink" style="display:inline-block;background:#171717;color:#ffffff;font-size:14px;font-weight:600;text-decoration:none;padding:12px 24px;border-radius:8px;">
                Verify my email
              </a>
            </td>
          </tr>
          <tr>
            <td style="font-size:12px;line-height:1.6;color:#737373;">
              This link expires in 24 hours. If you did not create this account, you can ignore this email.<br/><br/>
              If the button does not work, copy this link into your browser:<br/>
              <span style="color:#404040;">$safeLink</span>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    /**
     * HTML template for order confirmation email.
     */
    private function orderConfirmationHtml(string $customerName, array $orderData): string
    {
        $safeName = htmlspecialchars($customerName, ENT_QUOTES, 'UTF-8');
        $orderId = (int) $orderData['id'];
        $totalAmount = htmlspecialchars($orderData['total_amount'] ?? '0.00', ENT_QUOTES, 'UTF-8');
        $subtotal = htmlspecialchars($orderData['subtotal_amount'] ?? $orderData['total_amount'] ?? '0.00', ENT_QUOTES, 'UTF-8');
        $shipping = htmlspecialchars($orderData['shipping_cost'] ?? '0.00', ENT_QUOTES, 'UTF-8');
        $shippingLabel = ((float) ($orderData['shipping_cost'] ?? 0)) > 0 ? $shipping . ' MAD' : 'Free';
        $discountAmount = (float) ($orderData['discount_amount'] ?? 0);
        $discount = htmlspecialchars($orderData['discount_amount'] ?? '0.00', ENT_QUOTES, 'UTF-8');
        $couponCode = htmlspecialchars((string) ($orderData['coupon_code'] ?? ''), ENT_QUOTES, 'UTF-8');
        $discountLabel = $couponCode !== '' ? "Discount ($couponCode)" : 'Discount';
        $shippingAddress = htmlspecialchars($orderData['shipping_address'] ?? '', ENT_QUOTES, 'UTF-8');
        $paymentMethod = htmlspecialchars($orderData['payment_method'] ?? '', ENT_QUOTES, 'UTF-8');

        // Build items list
        $itemsHtml = '';
        if (!empty($orderData['items'])) {
            foreach ($orderData['items'] as $item) {
                $productName = htmlspecialchars($item['product_name'] ?? '', ENT_QUOTES, 'UTF-8');
                $size = htmlspecialchars($item['size'] ?? '', ENT_QUOTES, 'UTF-8');
                $color = htmlspecialchars($item['color'] ?? '', ENT_QUOTES, 'UTF-8');
                $quantity = (int) ($item['quantity'] ?? 1);
                $price = htmlspecialchars($item['price_at_purchase'] ?? '0.00', ENT_QUOTES, 'UTF-8');

                $itemsHtml .= <<<HTML
              <tr>
                <td style="padding:8px 0;border-bottom:1px solid #e5e5e5;">
                  <strong>$productName</strong><br/>
                  <span style="color:#737373;font-size:12px;">Size: $size | Color: $color</span>
                </td>
                <td style="padding:8px 0;border-bottom:1px solid #e5e5e5;text-align:right;">$quantity</td>
                <td style="padding:8px 0;border-bottom:1px solid #e5e5e5;text-align:right;">$price MAD</td>
              </tr>
HTML;
            }
        }

        $paymentMethodText = match ($paymentMethod) {
            'cod' => 'Cash on Delivery',
            'whatsapp' => 'Order via WhatsApp',
            'card' => 'Credit/Debit Card',
            default => ucfirst($paymentMethod),
        };

        $discountRow = $discountAmount > 0
            ? '<tr><td colspan="2" style="padding:4px 0 0 0;">' . $discountLabel
                . '</td><td style="padding:4px 0 0 0;text-align:right;">-' . $discount . ' MAD</td></tr>'
            : '';

        return <<<HTML
<!doctype html>
<html>
<body style="margin:0;padding:0;background:#fafafa;font-family:Arial,Helvetica,sans-serif;color:#171717;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fafafa;padding:32px 16px;">
    <tr>
      <td align="center">
        <table role="presentation" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border:1px solid #e5e5e5;border-radius:12px;padding:32px;">
          <tr>
            <td style="font-family:Georgia,'Times New Roman',serif;font-size:24px;color:#171717;padding-bottom:16px;">
              Luce Bianca
            </td>
          </tr>
          <tr>
            <td style="font-size:14px;line-height:1.6;color:#404040;">
              Hi $safeName,<br/><br/>
              Thank you for your order! We've received it and will start processing shortly.
            </td>
          </tr>
          <tr>
            <td style="padding:24px 0;">
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fafafa;border-radius:8px;padding:16px;">
                <tr>
                  <td style="font-size:14px;font-weight:600;color:#171717;">Order #$orderId</td>
                </tr>
              </table>
            </td>
          </tr>
          <tr>
            <td>
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;">
                <tr style="font-weight:600;border-bottom:2px solid #171717;">
                  <td style="padding:8px 0;">Item</td>
                  <td style="padding:8px 0;text-align:right;">Qty</td>
                  <td style="padding:8px 0;text-align:right;">Price</td>
                </tr>
                $itemsHtml
                <tr>
                  <td colspan="2" style="padding:8px 0 0 0;">Subtotal</td>
                  <td style="padding:8px 0 0 0;text-align:right;">$subtotal MAD</td>
                </tr>
                {$discountRow}
                <tr>
                  <td colspan="2" style="padding:4px 0 0 0;">Shipping</td>
                  <td style="padding:4px 0 0 0;text-align:right;">$shippingLabel</td>
                </tr>
                <tr style="font-weight:600;">
                  <td colspan="2" style="padding:16px 0 8px 0;">Total</td>
                  <td style="padding:16px 0 8px 0;text-align:right;">$totalAmount MAD</td>
                </tr>
              </table>
            </td>
          </tr>
          <tr>
            <td style="padding:24px 0;border-top:1px solid #e5e5e5;">
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;">
                <tr>
                  <td style="color:#737373;padding:4px 0;">Payment Method:</td>
                  <td style="text-align:right;padding:4px 0;">$paymentMethodText</td>
                </tr>
                <tr>
                  <td style="color:#737373;padding:4px 0;">Shipping Address:</td>
                  <td style="text-align:right;padding:4px 0;">$shippingAddress</td>
                </tr>
              </table>
            </td>
          </tr>
          <tr>
            <td style="font-size:12px;line-height:1.6;color:#737373;padding-top:16px;">
              We'll send you another email when your order ships. If you have any questions, feel free to reply to this email.
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    /**
     * HTML template for shipping status update email.
     */
    private function shippingStatusHtml(string $customerName, array $orderData): string
    {
        $safeName = htmlspecialchars($customerName, ENT_QUOTES, 'UTF-8');
        $orderId = (int) $orderData['id'];
        $status = $orderData['status'] ?? 'processing';

        $statusMessage = match ($status) {
            'processing' => 'Your order is being prepared and will ship soon.',
            'shipped' => 'Your order has been shipped and is on its way to you.',
            'delivered' => 'Your order has been delivered. We hope you enjoy your purchase!',
            default => 'Your order status has been updated.',
        };

        $statusColor = match ($status) {
            'processing' => '#f59e0b',
            'shipped' => '#3b82f6',
            'delivered' => '#10b981',
            default => '#737373',
        };

        return <<<HTML
<!doctype html>
<html>
<body style="margin:0;padding:0;background:#fafafa;font-family:Arial,Helvetica,sans-serif;color:#171717;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fafafa;padding:32px 16px;">
    <tr>
      <td align="center">
        <table role="presentation" cellpadding="0" cellspacing="0" style="max-width:480px;width:100%;background:#ffffff;border:1px solid #e5e5e5;border-radius:12px;padding:32px;">
          <tr>
            <td style="font-family:Georgia,'Times New Roman',serif;font-size:24px;color:#171717;padding-bottom:16px;">
              Luce Bianca
            </td>
          </tr>
          <tr>
            <td style="font-size:14px;line-height:1.6;color:#404040;">
              Hi $safeName,<br/><br/>
              $statusMessage
            </td>
          </tr>
          <tr>
            <td style="padding:24px 0;">
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fafafa;border-radius:8px;padding:16px;">
                <tr>
                  <td style="font-size:14px;color:#737373;">Order Number</td>
                  <td style="font-size:14px;font-weight:600;text-align:right;">#$orderId</td>
                </tr>
                <tr>
                  <td colspan="2" style="padding-top:8px;">
                    <span style="display:inline-block;background:$statusColor;color:#ffffff;font-size:12px;font-weight:600;padding:4px 12px;border-radius:4px;text-transform:uppercase;">$status</span>
                  </td>
                </tr>
              </table>
            </td>
          </tr>
          <tr>
            <td style="font-size:12px;line-height:1.6;color:#737373;">
              Questions about your order? Reply to this email and we'll be happy to help.
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    /**
     * HTML template for admin notification emails.
     */
    private function adminNotificationHtml(string $subject, string $message): string
    {
        $safeSubject = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');
        $safeMessage = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));

        return <<<HTML
<!doctype html>
<html>
<body style="margin:0;padding:0;background:#fafafa;font-family:Arial,Helvetica,sans-serif;color:#171717;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fafafa;padding:32px 16px;">
    <tr>
      <td align="center">
        <table role="presentation" cellpadding="0" cellspacing="0" style="max-width:480px;width:100%;background:#ffffff;border:1px solid #e5e5e5;border-radius:12px;padding:32px;">
          <tr>
            <td style="font-family:Georgia,'Times New Roman',serif;font-size:24px;color:#171717;padding-bottom:16px;">
              Luce Bianca Admin
            </td>
          </tr>
          <tr>
            <td style="font-size:16px;font-weight:600;color:#171717;padding-bottom:16px;">
              $safeSubject
            </td>
          </tr>
          <tr>
            <td style="font-size:14px;line-height:1.6;color:#404040;">
              $safeMessage
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }
}