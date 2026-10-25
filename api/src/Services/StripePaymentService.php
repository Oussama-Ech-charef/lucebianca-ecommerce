<?php

namespace App\Services;

use App\Core\Env;
use App\Models\Order;

/** Hosted Checkout: card details never pass through the application. */
final class StripePaymentService
{
    public const API_VERSION = '2026-09-30.endive';
    private ?\Closure $transport;

    /** The injected transport is a test seam, never an HTTP/environment override. */
    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport === null ? null : \Closure::fromCallable($transport);
    }

    public static function isConfigured(): bool
    {
        $key = trim((string) Env::get('STRIPE_SECRET_KEY', ''));
        return (str_starts_with($key, 'sk_test_') || (Env::isProduction() && str_starts_with($key, 'sk_live_')))
            && filter_var(Env::get('SITE_URL', ''), FILTER_VALIDATE_URL) !== false
            && in_array(parse_url((string) Env::get('SITE_URL'), PHP_URL_SCHEME), Env::isProduction() ? ['https'] : ['http', 'https'], true)
            && (!Env::isProduction() || str_starts_with((string) Env::get('STRIPE_WEBHOOK_SECRET', ''), 'whsec_'));
    }

    public function assertCanInitiate(): void
    {
        if (!self::isConfigured()) {
            throw new \RuntimeException('Stripe Checkout is not configured.');
        }
    }

    public function createCheckoutSession(Order $order, array $attempt): array
    {
        $this->assertCanInitiate();
        $base = rtrim((string) Env::get('SITE_URL'), '/');
        $query = $order->lookupToken !== null ? '?token=' . rawurlencode($order->lookupToken) . '&' : '?';
        $params = [
            'mode' => 'payment',
            'allowed_payment_method_types' => ['card'],
            'client_reference_id' => (string) $order->id,
            'metadata' => ['order_id' => (string) $order->id, 'attempt_reference' => $attempt['reference']],
            'payment_intent_data' => ['metadata' => ['order_id' => (string) $order->id, 'attempt_reference' => $attempt['reference']]],
            'success_url' => $base . '/payment/' . $order->id . $query . 'pay=success',
            'cancel_url' => $base . '/payment/' . $order->id . $query . 'pay=cancelled',
            'line_items' => [[
                'price_data' => [
                    'currency' => 'mad',
                    'unit_amount' => self::amountInCents($order->totalAmount),
                    'product_data' => ['name' => 'Luce Bianca order #' . $order->id],
                ],
                'quantity' => 1,
            ]],
        ];
        if ($order->email !== null && $order->email !== '') {
            $params['customer_email'] = $order->email;
        }
        // No time-dependent request parameters: retries of an attempt must
        // reproduce identical Stripe parameters and the same remote session.
        $session = $this->request('POST', '/checkout/sessions', $params, 'lb-checkout-' . $attempt['reference']);
        $this->validateSession($session, $order, $attempt);
        $url = $session['url'] ?? null;
        if (($session['status'] ?? '') === 'open' && (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_HOST) !== 'checkout.stripe.com')) {
            throw new \RuntimeException('Stripe returned an invalid Checkout URL.');
        }
        return $session;
    }

    public function retrieveCheckoutSession(string $id): array
    {
        return $this->request('GET', '/checkout/sessions/' . $this->sessionId($id));
    }

    public function expireCheckoutSession(string $id): array
    {
        return $this->request('POST', '/checkout/sessions/' . $this->sessionId($id) . '/expire', [], 'lb-expire-' . $id);
    }

    /** Verify the exact original bytes and all v1 signatures during rotation. */
    public function verifyWebhook(string $raw, string $header): array
    {
        $secret = trim((string) Env::get('STRIPE_WEBHOOK_SECRET', ''));
        if (!str_starts_with($secret, 'whsec_')) {
            throw new \RuntimeException('Stripe webhook verification is not configured.');
        }
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($name === 'v1') {
                $signatures[] = $value;
            }
        }
        if ($timestamp === null || abs(time() - $timestamp) > 300) {
            throw new \InvalidArgumentException('Invalid webhook signature.');
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $raw, $secret);
        $valid = false;
        foreach ($signatures as $signature) {
            $valid = hash_equals($expected, $signature) || $valid;
        }
        if (!$valid) {
            throw new \InvalidArgumentException('Invalid webhook signature.');
        }
        try {
            $event = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('Invalid webhook payload.');
        }
        if (!is_array($event) || !is_string($event['id'] ?? null) || !is_string($event['type'] ?? null)
            || !is_bool($event['livemode'] ?? null) || $event['livemode'] !== $this->isLiveMode()) {
            throw new \InvalidArgumentException('Invalid webhook payload or mode.');
        }
        return $event;
    }

    public function validateSession(array $session, Order $order, array $attempt): void
    {
        $id = $this->sessionId((string) ($session['id'] ?? ''));
        $metadata = $session['metadata'] ?? [];
        if (($attempt['provider'] ?? null) !== 'stripe'
            || ($session['object'] ?? '') !== 'checkout.session'
            || ($session['mode'] ?? '') !== 'payment'
            || ($session['livemode'] ?? null) !== $this->isLiveMode()
            || ($session['currency'] ?? '') !== 'mad'
            || !is_int($session['amount_total'] ?? null)
            || $session['amount_total'] !== self::amountInCents($order->totalAmount)
            || $session['amount_total'] !== self::amountInCents((string) $attempt['amount'])
            || ($metadata['order_id'] ?? null) !== (string) $order->id
            || ($metadata['attempt_reference'] ?? null) !== $attempt['reference']
            || ($session['client_reference_id'] ?? null) !== (string) $order->id
            || (($attempt['provider_reference'] ?? null) !== null && $attempt['provider_reference'] !== $id)) {
            throw new \InvalidArgumentException('Stripe Session does not match its order.');
        }
    }

    public static function amountInCents(string $amount): int
    {
        if (preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/D', $amount, $parts) !== 1) {
            throw new \InvalidArgumentException('Invalid payment amount.');
        }
        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    private function isLiveMode(): bool
    {
        return str_starts_with((string) Env::get('STRIPE_SECRET_KEY', ''), 'sk_live_');
    }

    private function sessionId(string $id): string
    {
        if (preg_match('/^cs_(?:test_|live_)?[A-Za-z0-9_]+$/D', $id) !== 1) {
            throw new \InvalidArgumentException('Invalid Stripe Session identifier.');
        }
        return $id;
    }

    private function request(string $method, string $path, array $params = [], ?string $idempotencyKey = null): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($method, $path, $params, $idempotencyKey);
        }
        $key = trim((string) Env::get('STRIPE_SECRET_KEY', ''));
        if (!self::isConfigured() || !function_exists('curl_init')) {
            throw new \RuntimeException('Stripe transport is unavailable.');
        }
        $headers = ['Stripe-Version: ' . self::API_VERSION, 'Content-Type: application/x-www-form-urlencoded'];
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        $curl = curl_init('https://api.stripe.com/v1' . $path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_USERPWD => $key . ':', CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            // Keep certificate verification enabled and use Windows' trusted
            // roots when PHP has no separately configured CA bundle.
            curl_setopt($curl, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($params));
        }
        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $transportError = curl_errno($curl);
        unset($curl);
        if (!is_string($raw)) {
            throw new \RuntimeException('Stripe connection failed (transport code ' . $transportError . ').');
        }
        if (!is_string($raw) || $status < 200 || $status >= 300) {
            $error = json_decode($raw, true)['error'] ?? [];
            $details = [];
            foreach (['type', 'code', 'param'] as $field) {
                if (is_string($error[$field] ?? null) && preg_match('/^[A-Za-z0-9_\[\].-]{1,100}$/D', $error[$field]) === 1) {
                    $details[] = $field . '=' . $error[$field];
                }
            }
            if (is_string($error['message'] ?? null) && str_contains($error['message'], 'Invalid Stripe API version')) {
                $details[] = 'api_version_unsupported';
            }
            throw new \RuntimeException('Stripe request failed (HTTP ' . $status . ($details === [] ? '' : '; ' . implode('; ', $details)) . ').');
        }
        $result = json_decode($raw, true);
        if (!is_array($result)) {
            throw new \RuntimeException('Stripe returned an invalid response.');
        }
        return $result;
    }
}
