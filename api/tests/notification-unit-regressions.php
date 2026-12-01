<?php

declare(strict_types=1);

/**
 * Dependency-free notification regressions (no database/server).
 *
 * Included by run-unit-tests.php. Covers the payload cipher, provider failure
 * classification and retry schedule. Database/outbox behavior lives in
 * notification-outbox-regressions.php under the API suite.
 */

use App\Services\EmailDeliveryException;
use App\Services\EmailService;
use App\Services\NotificationOutboxWorker;
use App\Services\NotificationSecretBox;

// --- Authenticated payload encryption ------------------------------------
$notificationBox = new NotificationSecretBox('unit-test-notification-master-secret-0123456789');
$notificationPlaintext = '{"token":"' . bin2hex(random_bytes(32)) . '","email":"unit@example.test"}';
$notificationEnvelopeA = $notificationBox->encrypt($notificationPlaintext);
$notificationEnvelopeB = $notificationBox->encrypt($notificationPlaintext);
check(str_starts_with($notificationEnvelopeA, 'v1.'), 'Notification cipher: uses a versioned envelope');
check($notificationEnvelopeA !== $notificationEnvelopeB, 'Notification cipher: uses a fresh nonce per message');
check($notificationBox->decrypt($notificationEnvelopeA) === $notificationPlaintext, 'Notification cipher: round-trips plaintext');
check(!str_contains($notificationEnvelopeA, 'unit@example.test'), 'Notification cipher: envelope contains no recipient');
check(!str_contains($notificationEnvelopeA, 'token'), 'Notification cipher: envelope contains no field names');

$notificationTampered = substr($notificationEnvelopeA, 0, -1)
    . (str_ends_with($notificationEnvelopeA, 'A') ? 'B' : 'A');
check(throws(static fn () => $notificationBox->decrypt($notificationTampered)), 'Notification cipher: rejects a tampered envelope');
check(throws(static fn () => $notificationBox->decrypt('not-an-envelope')), 'Notification cipher: rejects a malformed envelope');

$notificationWrongKey = new NotificationSecretBox('different-unit-test-master-secret-9876543210');
check(throws(static fn () => $notificationWrongKey->decrypt($notificationEnvelopeA)), 'Notification cipher: rejects a different key');
check(throws(static fn () => (new NotificationSecretBox('short'))->encrypt('payload')), 'Notification cipher: short master secret fails closed');
check(throws(static fn () => (new NotificationSecretBox(''))->decrypt((new NotificationSecretBox())->encrypt('payload'))), 'Notification cipher: empty master secret fails closed');

$notificationEnvBox = new NotificationSecretBox();
$notificationEnvEnvelope = $notificationEnvBox->encrypt('environment-secret-payload');
check($notificationEnvBox->decrypt($notificationEnvEnvelope) === 'environment-secret-payload',
    'Notification cipher: derives a usable key from the configured JWT secret');
check(throws(static fn () => (new NotificationSecretBox('x'))->encrypt('payload')),
    'Notification cipher: never falls back to a predictable key');

// --- Retry schedule -------------------------------------------------------
check(NotificationOutboxWorker::retryDelay(1) === 30, 'Notification retry: first failure waits 30 s');
check(NotificationOutboxWorker::retryDelay(2) === 60, 'Notification retry: backoff doubles');
check(NotificationOutboxWorker::retryDelay(7) === 1920, 'Notification retry: backoff follows exponential sequence');
check(NotificationOutboxWorker::retryDelay(8) === 3600, 'Notification retry: backoff caps at one hour');
check(NotificationOutboxWorker::retryDelay(99) === 3600, 'Notification retry: extreme attempt counts stay capped');
check(NotificationOutboxWorker::MAX_ATTEMPTS === 8 && NotificationOutboxWorker::RETENTION_DAYS === 30,
    'Notification retry: approved attempt/retention contract is pinned');

// --- Resend transport classification -------------------------------------
$notificationPreviousKey = getenv('RESEND_API_KEY');
$notificationPreviousFrom = getenv('RESEND_FROM_EMAIL');
putenv('RESEND_API_KEY=unit-notification-provider-key');
putenv('RESEND_FROM_EMAIL=notifications@unit.test');

try {
    $notificationClassify = static function (int $status, string|false $body = '{}'): array {
        $captured = [];
        $service = new EmailService(static function (array $request) use ($status, $body, &$captured): array {
            $captured[] = $request;
            return ['status' => $status, 'body' => $body];
        });
        $result = ['exception' => null, 'captured' => &$captured];
        try {
            $service->send('recipient@example.test', 'Subject', '<p>Body</p>', 'lb_unit_test_key');
        } catch (Throwable $e) {
            $result['exception'] = $e;
        }
        return $result;
    };

    $notificationOk = $notificationClassify(202, '{"id":"synthetic"}');
    check($notificationOk['exception'] === null, 'Email transport: 2xx is delivered');
    check(count($notificationOk['captured']) === 1
        && in_array('Idempotency-Key: lb_unit_test_key', $notificationOk['captured'][0]['headers'], true),
        'Email transport: sends the stable idempotency key header');
    check(str_contains($notificationOk['captured'][0]['content'], '"to":["recipient@example.test"]')
        && str_contains($notificationOk['captured'][0]['content'], '"from":"notifications@unit.test"'),
        'Email transport: builds the Resend JSON payload');

    $notificationCases = [
        [0, false, 'transport_unavailable', true, true],
        [408, '{}', 'provider_throttled', true, false],
        [429, '{}', 'provider_throttled', true, false],
        [500, '{}', 'provider_unavailable', true, true],
        [503, '{}', 'provider_unavailable', true, true],
        [400, '{}', 'provider_rejected', false, false],
        [401, '{}', 'provider_auth', false, false],
        [403, '{}', 'provider_auth', false, false],
        [409, '{}', 'idempotency_conflict', true, false],
    ];
    foreach ($notificationCases as [$status, $body, $code, $retryable, $ambiguous]) {
        $case = $notificationClassify($status, $body);
        $exception = $case['exception'];
        check($exception instanceof EmailDeliveryException
            && $exception->errorCode === $code
            && $exception->retryable === $retryable
            && $exception->ambiguous === $ambiguous,
            "Email transport: status {$status} is classified as {$code}");
        check($exception === null || !str_contains($exception->getMessage(), 'recipient@example.test'),
            "Email transport: status {$status} never echoes the recipient");
    }

    $notificationInvalidKey = new EmailService(static fn (): array => ['status' => 200, 'body' => '{}']);
    check(throws(static fn () => $notificationInvalidKey->send('recipient@example.test', 'Subject', '<p>Body</p>', 'bad key!')),
        'Email transport: rejects an invalid idempotency key before sending');

    $notificationCalls = [];
    $notificationSummary = new EmailService(static function (array $request) use (&$notificationCalls): array {
        $notificationCalls[] = $request;
        return ['status' => 200, 'body' => '{}'];
    });
    $notificationSummary->sendLowStockSummary('admin@example.test', 901, [
        ['product_name' => 'First', 'size' => 'M', 'color' => 'Black', 'stock' => 1],
        ['product_name' => 'Second', 'size' => 'L', 'color' => 'White', 'stock' => 2],
    ], 'lb_low_stock_summary');
    check(count($notificationCalls) === 1, 'Low-stock mail: one aggregated provider call');
    check(str_contains($notificationCalls[0]['content'], 'Order #901')
        && str_contains($notificationCalls[0]['content'], 'First')
        && str_contains($notificationCalls[0]['content'], 'Second'),
        'Low-stock mail: one body contains every affected variant');
} finally {
    $notificationPreviousKey === false ? putenv('RESEND_API_KEY') : putenv('RESEND_API_KEY=' . $notificationPreviousKey);
    $notificationPreviousFrom === false ? putenv('RESEND_FROM_EMAIL') : putenv('RESEND_FROM_EMAIL=' . $notificationPreviousFrom);
}

// Missing provider credentials must still fail closed in production; an
// explicitly injected transport (test seam only) does not require a real key.
$notificationSavedKey = getenv('RESEND_API_KEY');
putenv('RESEND_API_KEY');
try {
    $notificationUnconfigured = new EmailService();
    $notificationUnconfiguredException = null;
    try {
        $notificationUnconfigured->send('recipient@example.test', 'Subject', '<p>Body</p>');
    } catch (EmailDeliveryException $e) {
        $notificationUnconfiguredException = $e;
    }
    check($notificationUnconfiguredException !== null
        && $notificationUnconfiguredException->errorCode === 'provider_not_configured'
        && $notificationUnconfiguredException->retryable === false,
        'Email transport: missing production credentials fail closed');

    $notificationSeamCalls = 0;
    $notificationSeam = new EmailService(static function () use (&$notificationSeamCalls): array {
        $notificationSeamCalls++;
        return ['status' => 202, 'body' => '{"id":"synthetic"}'];
    });
    $notificationSeam->send('recipient@example.test', 'Subject', '<p>Body</p>', 'lb_unit_seam');
    check($notificationSeamCalls === 1, 'Email transport: injected test transport does not require a provider key');
} finally {
    $notificationSavedKey === false
        ? putenv('RESEND_API_KEY')
        : putenv('RESEND_API_KEY=' . $notificationSavedKey);
}
