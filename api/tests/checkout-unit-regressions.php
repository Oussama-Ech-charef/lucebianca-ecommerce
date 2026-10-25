<?php

/** Pure checkout boundary regressions, included by run-unit-tests.php. */
declare(strict_types=1);

use App\Core\ClientIpResolver;
use App\Core\Env;
use App\Core\ErrorLogger;
use App\Core\Request;
use App\Services\WhatsAppRecipient;

$checkoutEnvironment = (new ReflectionClass(Env::class))->getProperty('values');
$checkoutSavedEnvironment = $checkoutEnvironment->getValue();
$checkoutHadRemote = array_key_exists('REMOTE_ADDR', $_SERVER);
$checkoutSavedRemote = $_SERVER['REMOTE_ADDR'] ?? null;
$checkoutSavedProxyEnvironment = getenv('TRUSTED_PROXIES');
try {
    putenv('TRUSTED_PROXIES');
    $checkoutResolveIp = static function (string $remote, string $trusted, ?string $forwarded = null)
        use ($checkoutEnvironment, $checkoutSavedEnvironment): string {
        $_SERVER['REMOTE_ADDR'] = $remote;
        $checkoutEnvironment->setValue(null, array_merge($checkoutSavedEnvironment, ['TRUSTED_PROXIES' => $trusted]));
        return ClientIpResolver::resolve(new Request('GET', '/api/cart', [], [],
            $forwarded === null ? [] : ['X-Forwarded-For' => $forwarded]));
    };
    check($checkoutResolveIp('198.51.100.20', '') === '198.51.100.20', 'Client IP: direct request uses its network peer');
    check($checkoutResolveIp('198.51.100.20', '', '203.0.113.99') === '198.51.100.20', 'Client IP: untrusted peer cannot choose its rate-limit address');
    check($checkoutResolveIp('10.0.0.2', '10.0.0.2', '203.0.113.99, 198.51.100.20') === '198.51.100.20',
        'Client IP: attacker-controlled left hop cannot bypass the trusted edge');
    check($checkoutResolveIp('10.0.0.2', '10.0.0.0/8,192.0.2.0/24', '203.0.113.99,198.51.100.20,192.0.2.3') === '198.51.100.20',
        'Client IP: multiple trusted proxies resolve to the nearest untrusted hop');
    check($checkoutResolveIp('10.128.10.4', '10.128.0.0/17', '198.51.100.20') === '198.51.100.20',
        'Client IP: partial-byte IPv4 CIDR accepts an in-range proxy');
    check($checkoutResolveIp('10.128.200.4', '10.128.0.0/17', '198.51.100.20') === '10.128.200.4',
        'Client IP: partial-byte IPv4 CIDR rejects an out-of-range peer');
    check($checkoutResolveIp('2001:db8::2', '2001:db8::/32', '2001:db9::20') === '2001:db9::20',
        'Client IP: IPv6 CIDR supports a trusted IPv6 edge');
    check($checkoutResolveIp('2001:db8:1::2', '2001:db8::/33', '198.51.100.20') === '198.51.100.20',
        'Client IP: partial-byte IPv6 CIDR accepts an in-range proxy');
    check($checkoutResolveIp('2001:db8:8000::2', '2001:db8::/33', '198.51.100.20') === '2001:db8:8000::2',
        'Client IP: partial-byte IPv6 CIDR rejects an out-of-range peer');
    check($checkoutResolveIp('::1', '::1', '198.51.100.20') === '198.51.100.20',
        'Client IP: exact trusted IPv6 proxy may forward an IPv4 client');
    foreach (['unknown,198.51.100.20', '198.51.100.20,', ''] as $checkoutMalformedForwarding) {
        check($checkoutResolveIp('10.0.0.2', '10.0.0.2', $checkoutMalformedForwarding) === '10.0.0.2',
            'Client IP: malformed forwarded chain fails closed to the peer');
    }
    check($checkoutResolveIp('10.0.0.2', 'not-an-ip/24,10.0.0.0/no,2001:db8::/129', '198.51.100.20') === '10.0.0.2',
        'Client IP: malformed trusted-proxy configuration grants no trust');
    check($checkoutResolveIp('invalid-network-peer', '10.0.0.0/8', '198.51.100.20') === '0.0.0.0',
        'Client IP: invalid network peer cannot be rescued by a spoofed header');
} finally {
    $checkoutEnvironment->setValue(null, $checkoutSavedEnvironment);
    if ($checkoutHadRemote) {
        $_SERVER['REMOTE_ADDR'] = $checkoutSavedRemote;
    } else {
        unset($_SERVER['REMOTE_ADDR']);
    }
    if ($checkoutSavedProxyEnvironment === false) {
        putenv('TRUSTED_PROXIES');
    } else {
        putenv('TRUSTED_PROXIES=' . $checkoutSavedProxyEnvironment);
    }
}

check(WhatsAppRecipient::normalize(' +212 (600) 000-000 ') === '212600000000',
    'WhatsApp: configured international recipient normalizes separators');
check(WhatsAppRecipient::normalize('+1 (415) 555-0100') === '14155550100',
    'WhatsApp: normalized recipient supports another country code');
check(WhatsAppRecipient::isConfiguredNumber('12345678') && WhatsAppRecipient::isConfiguredNumber('123456789012345'),
    'WhatsApp: supported eight- and fifteen-digit boundaries are accepted');
foreach ([null, '', '212612345678', '+212 (612) 345-678', '1234567', '1234567890123456',
    '012345678', 'https://wa.me/12345678', 'javascript:12345678', '12345678?text=extra', '1234abcd5678'] as $checkoutInvalidRecipient) {
    check(WhatsAppRecipient::normalize($checkoutInvalidRecipient) === null
        && !WhatsAppRecipient::isConfiguredNumber($checkoutInvalidRecipient),
        'WhatsApp: empty, placeholder, malformed or out-of-range recipient is rejected');
}

$checkoutSyntheticTestKey = 'sk_' . 'test_' . 'SyntheticRegressionOnly123';
$checkoutSyntheticLiveKey = 'sk_' . 'live_' . 'SyntheticRegressionOnly456';
$checkoutSyntheticWebhookKey = 'whsec_' . 'SyntheticRegressionOnly789';
$checkoutRedactedContext = ErrorLogger::redact([
    'Idempotency-Key' => 'synthetic-checkout-request-key',
    'STRIPE_SECRET_KEY' => $checkoutSyntheticTestKey,
    'stripe_webhook_secret' => $checkoutSyntheticWebhookKey,
    'public_flag' => true,
]);
check($checkoutRedactedContext['Idempotency-Key'] === '[redacted]'
    && $checkoutRedactedContext['STRIPE_SECRET_KEY'] === '[redacted]'
    && $checkoutRedactedContext['stripe_webhook_secret'] === '[redacted]'
    && $checkoutRedactedContext['public_flag'] === true,
    'Logging: structured checkout and Stripe credentials are redacted without hiding public context');
$checkoutRedactedMessage = ErrorLogger::redact('Provider diagnostics ' . $checkoutSyntheticTestKey . ' '
    . $checkoutSyntheticLiveKey . ' ' . $checkoutSyntheticWebhookKey);
check(!str_contains($checkoutRedactedMessage, $checkoutSyntheticTestKey)
    && !str_contains($checkoutRedactedMessage, $checkoutSyntheticLiveKey)
    && !str_contains($checkoutRedactedMessage, $checkoutSyntheticWebhookKey)
    && substr_count($checkoutRedactedMessage, '[redacted]') === 3,
    'Logging: embedded Stripe test, live and webhook key shapes are redacted');
