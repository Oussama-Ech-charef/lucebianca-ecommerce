<?php

/** Included by run-api-tests.php against its isolated synthetic database. */
declare(strict_types=1);

use App\Core\Auth;
use App\Core\ConflictException;
use App\Core\Env;
use App\Core\InvalidCredentialsException;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\GoogleIdentityVerifier;

require_once dirname(__DIR__) . '/src/autoload.php';
Env::load((string) $envFile);
if (Env::get('APP_ENV') !== 'testing'
    || preg_match('/^lucebianca_test(?:_[A-Za-z0-9_]+)?$/D', (string) Env::get('DB_NAME', '')) !== 1) {
    throw new RuntimeException('Auth regressions require the isolated API test environment.');
}
date_default_timezone_set((string) Env::get('APP_TIMEZONE', 'Africa/Casablanca'));

$authExpects = static function (callable $operation, string $exceptionClass): bool {
    try {
        $operation();
        return false;
    } catch (Throwable $e) {
        return $e instanceof $exceptionClass;
    }
};
$authSafeCheck = static function (bool $condition, string $label): void {
    // The shared assertion helper prints the last body on failure; auth
    // payloads contain credentials and must never become console evidence.
    $GLOBALS['lastRaw'] = '[auth response omitted]';
    check($condition, $label);
};
$authUsers = new UserRepository();
$authService = new AuthService();
$authProvider = new class implements GoogleIdentityVerifier {
    public array $claims = [];
    public function verifyIdToken(string $idToken): array
    {
        if ($idToken !== 'synthetic-google-proof') {
            throw new InvalidCredentialsException('Invalid synthetic provider proof.');
        }
        return $this->claims;
    }
};
$authGoogle = new AuthService($authProvider);
$authPassword = 'synthetic-password-123';
$authPasswordHash = password_hash($authPassword, PASSWORD_DEFAULT);
$authOtherId = $authUsers->create('Other auth fixture', 'auth-other@example.test', $authPasswordHash, null, null, true);

// Both verified and unverified password accounts require explicit linking.
foreach ([false, true] as $authVerified) {
    $authEmail = $authVerified ? 'auth-verified@example.test' : 'auth-unverified@example.test';
    $authUserId = $authUsers->create('Local auth fixture', $authEmail, $authPasswordHash, null, null, $authVerified);
    $authProvider->claims = ['sub' => 'synthetic-google-' . $authUserId, 'email' => $authEmail, 'name' => 'Provider fixture', 'email_verified' => true];
    $authSafeCheck(
        $authExpects(fn () => $authGoogle->loginWithGoogle('synthetic-google-proof'), ConflictException::class),
        'Google email collision requires existing-account authentication (' . ($authVerified ? 'verified' : 'unverified') . ')'
    );
    $authAfterRejection = $authUsers->findById($authUserId);
    $authSafeCheck($authAfterRejection->googleId === null
        && $authAfterRejection->emailVerified === $authVerified
        && $authAfterRejection->passwordHash === $authPasswordHash,
        'Google rejected collision preserves local credentials and verification state');
    $authSafeCheck(
        $authExpects(fn () => $authGoogle->loginWithGoogle('synthetic-google-proof', $authOtherId, 0), ConflictException::class),
        'Google linking rejects another authenticated customer'
    );
    $authLinked = $authGoogle->loginWithGoogle('synthetic-google-proof', $authUserId, 0);
    $authLinkedUser = $authUsers->findById($authUserId);
    $authSafeCheck((int) $authLinked['user']['id'] === $authUserId && $authLinkedUser->emailVerified
        && $authLinkedUser->googleId === $authProvider->claims['sub']
        && password_verify($authPassword, $authLinkedUser->passwordHash),
        'Explicit Google linking proves both identities and preserves the password');
    $authGoogleRelogin = $authGoogle->loginWithGoogle('synthetic-google-proof');
    $authSafeCheck((int) $authGoogleRelogin['user']['id'] === $authUserId, 'Existing Google identity signs in without a local bearer');
    $authProvider->claims['sub'] .= '-different';
    $authSafeCheck(
        $authExpects(fn () => $authGoogle->loginWithGoogle('synthetic-google-proof', $authUserId, 0), ConflictException::class),
        'Google linking cannot replace a different linked provider identity'
    );
}
$authProvider->claims = ['sub' => 'synthetic-google-new', 'email' => 'auth-new-google@example.test', 'name' => 'New Google fixture', 'email_verified' => true];
$authNewGoogle = $authGoogle->loginWithGoogle('synthetic-google-proof');
$authSafeCheck($authNewGoogle['user']['email_verified'] === true
    && $authUsers->findById((int) $authNewGoogle['user']['id'])->googleId === 'synthetic-google-new',
    'New provider identity creates a verified account');
$authSafeCheck($authExpects(fn () => $authGoogle->loginWithGoogle('invalid-synthetic-proof'), InvalidCredentialsException::class),
    'Invalid provider proof is rejected without network access');
$authProvider->claims = ['sub' => 'synthetic-unmatched-google', 'email' => 'auth-unmatched-google@example.test', 'name' => null, 'email_verified' => true];
$authSafeCheck($authExpects(fn () => $authGoogle->loginWithGoogle('synthetic-google-proof', $authOtherId, 0), ConflictException::class)
    && $authUsers->findByEmail('auth-unmatched-google@example.test') === null,
    'Authenticated Google linking cannot silently switch or create a different customer');

// A completed reset consumes the token and revokes access across every
// customer authorization path, including legacy tokens without cv.
$authEpochEmail = 'auth-epoch@example.test';
$authEpochId = $authUsers->create('Epoch fixture', $authEpochEmail, $authPasswordHash, null, null, true);
$authBeforeReset = $authService->login($authEpochEmail, $authPassword);
$authLegacyJwt = Auth::issue($authEpochId);
$authSafeCheck((int) Auth::verifyCustomer($authLegacyJwt)['sub'] === $authEpochId, 'Legacy customer JWT remains valid before any credential change');
$authResetToken = bin2hex(random_bytes(32));
$authUsers->setPasswordReset($authEpochId, hash('sha256', $authResetToken), date('Y-m-d H:i:s', time() + 3600), date('Y-m-d H:i:s'));
$authLookup = bin2hex(random_bytes(32));
$authOrderInsert = $pdo->prepare(
    "INSERT INTO orders (user_id, status, total_amount, subtotal_amount, shipping_cost, shipping_address, city, postal_code, customer_name, phone, email, lookup_token, payment_method, payment_status)
     VALUES (?, 'pending', '10.00', '10.00', '0.00', 'Synthetic address', 'Test city', '00000', 'Epoch fixture', '0600000000', ?, ?, 'card', 'pending')"
);
$authOrderInsert->execute([$authEpochId, $authEpochEmail, $authLookup]);
$authOrderId = (int) $pdo->lastInsertId();
$authOldBearer = ['Authorization' => 'Bearer ' . $authBeforeReset['token']];
[$authStatus] = httpRequest('GET', '/api/orders/' . $authOrderId, null, $authOldBearer);
$authSafeCheck($authStatus === 200, 'Current customer token reads its own order before reset');
$authService->resetPassword($authResetToken, 'replacement-password-456');
$authEpochUser = $authUsers->findById($authEpochId);
$authSafeCheck($authEpochUser->credentialVersion === 1 && $authEpochUser->passwordResetHash === null
    && password_verify('replacement-password-456', $authEpochUser->passwordHash),
    'Password reset updates credentials, consumes reset proof and advances epoch');
$authSafeCheck($authExpects(fn () => $authService->resetPassword($authResetToken, 'replayed-password-789'), InvalidCredentialsException::class),
    'Completed reset token cannot change the password twice');
$authSafeCheck($authExpects(fn () => Auth::verifyCustomer($authLegacyJwt), RuntimeException::class),
    'Credential change rejects legacy access tokens immediately');
$authSafeCheck($authExpects(fn () => $authService->refresh($authBeforeReset['refresh_token']), InvalidCredentialsException::class),
    'Credential change rejects all prior refresh tokens');
foreach (['/api/account', '/api/wishlist'] as $authPath) {
    [$authStatus] = httpRequest('GET', $authPath, null, $authOldBearer);
    $authSafeCheck($authStatus === 401, 'Credential change rejects old customer token on ' . $authPath);
}
foreach (['/api/orders/' . $authOrderId, '/api/payments/status/' . $authOrderId] as $authPath) {
    [$authStatus] = httpRequest('GET', $authPath, null, $authOldBearer);
    $authSafeCheck($authStatus === 404, 'Credential change removes old token ownership on ' . $authPath);
}
[, , $authCsrf] = httpRequest('GET', '/api/csrf-token');
$authCsrfHeaders = ['X-CSRF-Token' => $authCsrf['csrf_token'] ?? ''];
[$authStatus] = httpRequest('POST', '/api/orders', [], $authOldBearer + $authCsrfHeaders);
$authSafeCheck($authStatus === 401, 'Expired supplied checkout identity is rejected instead of creating a guest order');
[$authStatus] = httpRequest('POST', '/api/auth/google', ['id_token' => 'synthetic-unused-proof'], $authOldBearer);
$authSafeCheck($authStatus === 401, 'Expired linking session is rejected before any outbound provider request');
[$authStatus] = httpRequest('POST', '/api/products/test-tee/reviews', ['rating' => 5, 'comment' => 'Synthetic review'], $authOldBearer + $authCsrfHeaders);
$authSafeCheck($authStatus === 401, 'Credential change rejects old token before review mutation');
$authAfterReset = $authService->login($authEpochEmail, 'replacement-password-456');
$authSafeCheck((Auth::verify($authAfterReset['token'])['cv'] ?? null) === 1, 'Post-reset login issues the current credential version');
[$authStatus] = httpRequest('GET', '/api/orders/' . $authOrderId, null, ['Authorization' => 'Bearer ' . $authAfterReset['token']]);
$authSafeCheck($authStatus === 200, 'Post-reset current customer token retains order ownership');
$authSafeCheck($authExpects(fn () => $authService->login($authEpochEmail, $authPassword), InvalidCredentialsException::class),
    'Post-reset login rejects the previous password');
$authProvider->claims = ['sub' => 'synthetic-epoch-google', 'email' => $authEpochEmail, 'name' => null, 'email_verified' => true];
$authSafeCheck($authExpects(fn () => $authGoogle->loginWithGoogle('synthetic-google-proof', $authEpochId, 0), InvalidCredentialsException::class)
    && $authUsers->findById($authEpochId)->googleId === null,
    'Google linking rechecks credential version after provider verification');

// Resends preserve live links and enforce a normalized address cooldown.
$authResendId = $authUsers->create('Resend fixture', 'auth-resend@example.test', $authPasswordHash);
$authVerification = bin2hex(random_bytes(32));
$authUsers->setEmailVerification($authResendId, $authVerification, date('Y-m-d H:i:s', time() + 3600));
$authService->resendVerification('auth-resend@example.test');
$authSafeCheck($authUsers->findById($authResendId)->emailVerificationToken === $authVerification,
    'Verification resend preserves a still-valid emailed link');
$authExpiredVerification = bin2hex(random_bytes(32));
$authUsers->setEmailVerification($authResendId, $authExpiredVerification, date('Y-m-d H:i:s', time() - 60));
$authService->resendVerification('AUTH-RESEND@example.test');
$authSafeCheck($authUsers->findById($authResendId)->emailVerificationToken === $authExpiredVerification,
    'Normalized per-address verification cooldown suppresses repeated sends and mutations');
$authSafeCheck(!App\Core\Database::get()->inTransaction(), 'Auth success and rejection paths leave no dangling transaction');
