<?php

declare(strict_types=1);

/** Creates and immediately expires one synthetic sandbox Session; no database. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require __DIR__ . '/../src/autoload.php';
App\Core\Env::load(__DIR__ . '/../.env');
if (!str_starts_with((string) App\Core\Env::get('STRIPE_SECRET_KEY', ''), 'sk_test_')
    || App\Core\Env::isProduction()) {
    fwrite(STDERR, "Refusing sandbox verification outside a local/test-key environment.\n");
    exit(1);
}
$stripe = new App\Services\StripePaymentService();
$session = null;
try {
    $order = new App\Models\Order(
        id: 2147483647, userId: null, status: 'pending', totalAmount: '10.00',
        shippingAddress: 'Synthetic sandbox fixture', city: 'Synthetic', postalCode: '00000',
        customerName: 'Synthetic sandbox fixture', phone: '0000000000', email: null,
        paymentMethod: 'card', paymentStatus: 'pending', createdAt: date('Y-m-d H:i:s')
    );
    $attempt = ['reference' => 'LB-2147483647-' . time() . random_int(100000000, 999999999), 'provider' => 'stripe',
        'provider_reference' => null, 'amount' => '10.00'];
    $session = $stripe->createCheckoutSession($order, $attempt);
    if (($session['livemode'] ?? true) !== false || ($session['amount_total'] ?? null) !== 1000) {
        throw new RuntimeException('Synthetic sandbox Session verification failed.');
    }
    $expired = $stripe->expireCheckoutSession($session['id']);
    if (($expired['status'] ?? '') !== 'expired' || ($expired['livemode'] ?? true) !== false) {
        throw new RuntimeException('Synthetic sandbox Session could not be retired.');
    }
    echo "Stripe sandbox Checkout creation, MAD amount, and Session expiry passed. No payment was made.\n";
} catch (Throwable $error) {
    // Provider bodies, headers, keys, and Checkout URLs are never printed.
    $safe = preg_match('/^Stripe (?:connection|request) failed \((?:transport code|HTTP) \d+(?:; [A-Za-z0-9_=\[\].-]+)*\)\.$/D', $error->getMessage()) === 1
        ? $error->getMessage() : 'Stripe sandbox verification failed.';
    fwrite(STDERR, $safe . "\n");
    if (is_array($session) && is_string($session['id'] ?? null)) {
        try {
            $stripe->expireCheckoutSession($session['id']);
        } catch (Throwable) {
            fwrite(STDERR, "The synthetic test Session may require expiry in the Stripe sandbox Dashboard.\n");
        }
    }
    exit(1);
}
