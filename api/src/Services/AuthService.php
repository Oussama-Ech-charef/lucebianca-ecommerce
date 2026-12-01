<?php

namespace App\Services;

use App\Core\Auth;
use App\Core\ConflictException;
use App\Core\Database;
use App\Core\Env;
use App\Core\ErrorLogger;
use App\Core\InvalidCredentialsException;
use App\Core\RateLimiter;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\User;
use App\Repositories\RefreshTokenRepository;
use App\Repositories\UserRepository;

/**
 * AuthService — authentication business logic.
 *
 * Implements registration (password_hash, duplicate-email guard), login
 * (password_verify + JWT + refresh token issuance) and Google OAuth
 * (new identities or explicit authenticated linking). Password rule: MIN_PASSWORD_LENGTH = 8 —
 * a reasonable floor for this store's audience, enforced server-side here.
 *
 * Phase 16 (email verification): a verification link is emailed to new
 * password-registered customers via EmailService (Resend). Sending is
 * best-effort — a failed send never fails registration. Google accounts are
 * created already verified (Google proves the address) and never carry a
 * token. Verification is informational: login and checkout are not blocked
 * on it.
 */
final class AuthService
{
    private const MIN_PASSWORD_LENGTH = 8;

    /** Verification links stop working 24 h after issue. */
    private const VERIFICATION_TTL_SECONDS = 86400;

    private UserRepository $users;
    private RefreshTokenRepository $refreshTokens;
    private GoogleIdentityVerifier $google;
    private EmailService $email;
    private NotificationService $notifications;

    public function __construct(?GoogleIdentityVerifier $google = null, ?NotificationService $notifications = null)
    {
        $this->users         = new UserRepository();
        $this->refreshTokens = new RefreshTokenRepository();
        $this->google        = $google ?? new GoogleOAuthService();
        $this->email         = new EmailService();
        $this->notifications = $notifications ?? new NotificationService();
    }

    /**
     * Registers a new customer account and returns signed tokens.
     *
     * Validates every field server-side (spec 3.1), rejects a duplicate
     * email, hashes the password with password_hash(PASSWORD_DEFAULT),
     * then issues an access + refresh token pair.
     *
     * @throws ValidationException   When any input field fails validation.
     * @throws ConflictException     When the email is already registered.
     *
     * @return array{token: string, refresh_token: string, user: array} Auth payload
     *         to return verbatim to the client.
     */
    public function register(string $name, string $email, string $password, ?string $phone): array
    {
        $errors = Validator::validate(
            ['name' => $name, 'email' => $email, 'password' => $password, 'phone' => $phone],
            [
                'name'     => ['required', ['max_chars', 100]],
                'email'    => ['required', 'email', ['max_chars', 150]],
                'password' => ['required', ['min', self::MIN_PASSWORD_LENGTH], ['max_bytes', Validator::BCRYPT_MAX_PASSWORD_BYTES]],
                'phone'    => [['max_chars', 20]],
            ]
        );
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $email = strtolower(trim($email));
        $name  = trim($name);
        $phone = $phone === null ? null : trim($phone);

        if ($this->users->findByEmail($email) !== null) {
            // Simple message is fine for this store (not a high-security app).
            throw new ConflictException('Email already registered.');
        }

        $userId = $this->users->create(
            $name,
            $email,
            password_hash($password, PASSWORD_DEFAULT),
            $phone
        );

        // Phase 16: email the one-time verification link. Best-effort by
        // design — a failed send never fails registration (the account
        // exists, just unverified, and the user can resend from /account).
        try {
            $token  = $this->newVerificationToken();
            $this->users->setEmailVerification($userId, $token, $this->verificationExpiry());
            $user = $this->users->findById($userId);
            if ($user !== null) {
                $this->sendVerificationEmail($user);
            }
        } catch (\Throwable $e) {
            ErrorLogger::logEvent('warning', 'Verification email delivery failed during registration');
        }

        return $this->issueTokenPair($userId);
    }

    /**
     * Authenticates a customer and returns signed tokens.
     *
     * Looks up by email; the same generic exception is thrown whether the
     * email is unknown or the password is wrong, so the response never
     * reveals which one failed.
     *
     * @throws ValidationException         When required inputs are missing/invalid.
     * @throws InvalidCredentialsException When the credentials do not match.
     *
     * @return array{token: string, refresh_token: string, user: array} Auth payload.
     */
    public function login(string $email, string $password): array
    {
        $errors = Validator::validate(
            ['email' => $email, 'password' => $password],
            [
                'email'    => ['required', 'email'],
                'password' => ['required'],
            ]
        );
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $this->transactional(function () use ($email, $password): array {
            // Serialize password verification and issuance with password reset.
            $user = $this->users->findByEmail(strtolower(trim($email)), true);
            if ($user === null || !password_verify($password, $user->passwordHash)) {
                throw new InvalidCredentialsException('Invalid credentials.');
            }
            return $this->issueTokenPair($user->id);
        });
    }

    /**
     * Register/log in a user from a verified Google ID token.
     *
     * New Google identities create a verified account with a random password.
     * An email collision never grants a local account: linking requires an
     * authenticated session for that same customer. The credential epoch is
     * checked again under the user lock after provider verification.
     *
     * @param string $idToken The JWT returned by Google Identity Services.
     *
     * @throws InvalidCredentialsException When the token fails verification.
     * @throws \RuntimeException           When Google cannot be reached.
     *
     * @return array{token: string, refresh_token: string, user: array} Auth payload.
     */
    public function loginWithGoogle(string $idToken, ?int $authenticatedCustomerId = null, ?int $credentialVersion = null): array
    {
        $claims = $this->google->verifyIdToken($idToken);
        return $this->transactional(function () use ($claims, $authenticatedCustomerId, $credentialVersion): array {
            $user = $this->users->findByGoogleId($claims['sub'], true);
            if ($user === null) {
                $user = $this->users->findByEmail($claims['email'], true);
                if ($user === null) {
                    if ($authenticatedCustomerId !== null) {
                        throw new ConflictException('Choose the Google account matching your current account email.');
                    }
                    $userId = $this->users->create(
                        $claims['name'] ?? $this->defaultNameFromEmail($claims['email']),
                        $claims['email'],
                        password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                        null,
                        $claims['sub'],
                        true
                    );
                    return $this->issueTokenPair($userId);
                }

                // A provider-verified email does not prove ownership of an
                // existing local login. Require both identities before linking.
                if ($authenticatedCustomerId !== $user->id) {
                    throw new ConflictException('Sign in to your existing account before linking Google. You can reset your password if needed.');
                }
                if ($credentialVersion !== null && $credentialVersion !== $user->credentialVersion) {
                    throw new InvalidCredentialsException('Your session has ended. Please sign in again.');
                }
                if ($user->googleId !== null && $user->googleId !== $claims['sub']) {
                    throw new ConflictException('This account is already linked to a different Google account.');
                }
                $this->users->linkGoogle($user->id, $claims['sub']);
            } elseif ($authenticatedCustomerId !== null && $authenticatedCustomerId !== $user->id) {
                throw new ConflictException('This Google account belongs to a different customer account.');
            } elseif ($credentialVersion !== null && $credentialVersion !== $user->credentialVersion) {
                throw new InvalidCredentialsException('Your session has ended. Please sign in again.');
            }

            return $this->issueTokenPair($user->id);
        });
    }

    /**
     * Verifies a customer's email via their one-time link token.
     *
     * The token is single-use: marking the email verified also clears the
     * token and expiry, so the same link can never be replayed. Expired
     * links are rejected with a clear message directing the user to request
     * a new one (from /account or the resend endpoint).
     *
     * @throws ValidationException      When no token is supplied.
     * @throws InvalidCredentialsException When the token is unknown/already used
     *                                  or expired.
     */
    public function verifyEmail(string $token): void
    {
        $errors = Validator::validate(
            ['token' => $token],
            ['token' => ['required']]
        );
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $user = $this->users->findByEmailVerificationToken($token);

        if ($user === null) {
            throw new InvalidCredentialsException(
                'This verification link is invalid or has already been used.'
            );
        }

        $expiresAt = $user->emailVerificationExpiresAt;
        if ($expiresAt === null || strtotime($expiresAt) < time()) {
            throw new InvalidCredentialsException(
                'This verification link has expired. Request a new one from your account.'
            );
        }

        $this->users->markEmailVerified($user->id);
    }

    /**
     * Re-sends the verification email for an account.
     *
     * Anti-enumeration: the response is identical whether the email exists,
     * is already verified, or is unknown — only a real, unverified account
     * receives a link, subject to an address cooldown and route IP budget.
     * Still-valid links remain stable. Sending is best-effort like registration.
     *
     * @throws ValidationException When the email is missing/invalid.
     */
    public function resendVerification(string $email): void
    {
        $errors = Validator::validate(
            ['email' => $email],
            ['email' => ['required', 'email']]
        );
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $user = $this->users->findByEmail(strtolower(trim($email)));

        if ($user === null || $user->emailVerified) {
            return;
        }

        // Keep still-valid links stable. The address budget supplements the
        // route's IP limit without revealing whether a mailbox is registered.
        $limiter = new RateLimiter('verification_email', 1, 60);
        if (!$limiter->attempt(hash('sha256', strtolower(trim($email))))) {
            return;
        }
        if ($user->emailVerificationToken === null || $user->emailVerificationExpiresAt === null
            || strtotime($user->emailVerificationExpiresAt) <= time()) {
            $this->users->setEmailVerification($user->id, $this->newVerificationToken(), $this->verificationExpiry());
        }

        try {
            $user = $this->users->findById($user->id);
            if ($user !== null) {
                $this->sendVerificationEmail($user);
            }
        } catch (\Throwable $e) {
            ErrorLogger::logEvent('warning', 'Verification email delivery failed on resend');
        }
    }

    /**
     * Exchanges a still-valid refresh token for a fresh token pair.
     *
     * Rotation: the presented token is revoked here and only the newly
     * issued pair can be used from now on, so a stolen token works at
     * most once. The raw token is never compared — only its hash.
     *
     * @throws ValidationException         When no refresh token is supplied.
     * @throws InvalidCredentialsException When the token is unknown, revoked
     *                                     or expired.
     *
     * @return array{token: string, refresh_token: string, user: array} New
     *         auth payload (same shape as login/register).
     */
    public function refresh(string $refreshToken): array
    {
        $errors = Validator::validate(
            ['refresh_token' => $refreshToken],
            ['refresh_token' => ['required']]
        );
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $hash = $this->hashToken($refreshToken);
        $row  = $this->refreshTokens->findActive($hash);

        if ($row === null) {
            throw new InvalidCredentialsException('Invalid or expired refresh token.');
        }

        return $this->transactional(function () use ($hash, $row): array {
            // All session-changing flows lock the principal before token rows.
            $user = $this->users->findById((int) $row['user_id'], true);
            if ($user === null || $this->refreshTokens->findActive($hash, true) === null
                || !$this->refreshTokens->revokeActive($hash)) {
                throw new InvalidCredentialsException('Invalid or expired refresh token.');
            }
            return $this->issueTokenPair($user->id);
        });
    }

    /**
     * Logs a client out by revoking its refresh token.
     *
     * Idempotent: revoking an unknown/already-revoked token is a no-op, so
     * the client always gets a success response and repeat logouts are safe.
     *
     * @throws ValidationException When no refresh token is supplied.
     */
    public function logout(string $refreshToken): void
    {
        $errors = Validator::validate(
            ['refresh_token' => $refreshToken],
            ['refresh_token' => ['required']]
        );
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $this->refreshTokens->revoke($this->hashToken($refreshToken));
    }

    /**
     * Returns issuer time-to-live for logging/debugging.
     */
    public function tokenTtl(): int
    {
        return (int) Env::get('JWT_TTL_SECONDS', 3600);
    }

    /**
     * Issues an access token + a revocable refresh token, persists the
     * refresh token (hashed) and returns the client-facing auth payload.
     *
     * @param int $userId The authenticated/registered user's id.
     *
     * @return array{token: string, refresh_token: string, user: array}
     */
    private function issueTokenPair(int $userId): array
    {
        return $this->transactional(function () use ($userId): array {
            $user = $this->users->findById($userId, true);
            if ($user === null) {
                throw new InvalidCredentialsException('Account not found.');
            }
            $accessTtl  = (int) Env::get('JWT_TTL_SECONDS', 3600);
            $refreshTtl = (int) Env::get('JWT_REFRESH_TTL_SECONDS', 604800);
            $refreshToken = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
            $expiresAt = date('Y-m-d H:i:s', time() + $refreshTtl);
            $this->refreshTokens->create($userId, $this->hashToken($refreshToken), $expiresAt);
            return [
                'token' => Auth::issue($userId, 'user', $accessTtl, null, $user->credentialVersion),
                'refresh_token' => $refreshToken,
                'user' => $user->toArray(),
            ];
        });
    }

    /**
     * Deterministic SHA-256 hex hash of a refresh token — the only form the
     * raw token is ever persisted in.
     */
    private function hashToken(string $refreshToken): string
    {
        return hash('sha256', $refreshToken);
    }

    /**
     * A fresh, unguessable verification token (64 hex chars = 32 random bytes).
     */
    private function newVerificationToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * UTC datetime when a newly issued verification token stops being valid.
     */
    private function verificationExpiry(): string
    {
        return date('Y-m-d H:i:s', time() + self::VERIFICATION_TTL_SECONDS);
    }

    /**
     * The storefront origin the verification link must point at — the same
     * value the frontend uses as NEXT_PUBLIC_SITE_URL (see api/.env SITE_URL).
     */
    private function verificationBaseUrl(): string
    {
        return rtrim((string) Env::get('SITE_URL', 'http://localhost:3000'), '/');
    }

    /**
     * Emails the user's pending verification link. The token must already be
     * stored on the row (setEmailVerification) before this is called.
     */
    private function sendVerificationEmail(User $user): void
    {
        $link = $this->verificationBaseUrl()
            . '/verify-email?token='
            . rawurlencode((string) $user->emailVerificationToken);

        $this->email->sendVerificationEmail($user->email, $user->name, $link);
    }

    /**
     * Fallback display name from the email's local part when Google does not
     * provide one ("jane.doe@gmail.com" -> "jane.doe").
     */
    private function defaultNameFromEmail(string $email): string
    {
        $local = explode('@', $email)[0] ?? $email;

        return $local === '' ? 'Customer' : $local;
    }

    /** Password-reset links stop working 1 h after issue. */
    private const RESET_TTL_SECONDS = 3600;

    /**
     * Minimum time between reset-token replacements/messages for one account.
     * The cooldown is recipient-scoped and applies before any token mutation,
     * so repeat requests neither invalidate a usable link nor generate mail.
     */
    private const RESET_COOLDOWN_SECONDS = 900;

    /**
     * Starts a password reset (anti-enumeration: identical response whether
     * the email exists or not).
     *
     * For a real account the token replacement, cooldown anchor and encrypted
     * delivery intent commit in one transaction. Provider transport happens in
     * the outbox worker, never in this response path. A request inside the
     * recipient cooldown is a silent no-op; internal failures are logged (never
     * echoed) and swallowed so known and unknown addresses keep one contract.
     *
     * @throws ValidationException When the email is missing/invalid.
     */
    public function requestPasswordReset(string $email): void
    {
        $errors = Validator::validate(['email' => $email], ['email' => ['required', 'email']]);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $normalized = strtolower(trim($email));

        try {
            $this->transactional(function () use ($normalized): void {
                // Lock the account so concurrent requests cannot both replace
                // the token or enqueue a second message.
                $user = $this->users->findByEmail($normalized, true);
                if ($user === null) {
                    return;
                }
                if ($user->passwordResetIssuedAt !== null
                    && strtotime($user->passwordResetIssuedAt) > time() - self::RESET_COOLDOWN_SECONDS) {
                    return;
                }

                $raw = bin2hex(random_bytes(32));
                $hash = hash('sha256', $raw);
                $issuedAt = date('Y-m-d H:i:s');
                $expiresAt = date('Y-m-d H:i:s', time() + self::RESET_TTL_SECONDS);
                $this->users->setPasswordReset($user->id, $hash, $expiresAt, $issuedAt);
                // Encrypts the raw token/recipient before persisting intent.
                // A failure rolls the token change back with the enqueue.
                $this->notifications->enqueuePasswordReset($user, $raw, $expiresAt);
            });
        } catch (\Throwable) {
            // Anti-enumeration: the public response stays generic. Operators
            // can correlate the failure from the warning without PII.
            ErrorLogger::logEvent('warning', 'Password-reset request could not be persisted');
        }
    }

    /**
     * Completes a password reset with a one-time token.
     *
     * @throws ValidationException When token/password are missing or weak.
     * @throws InvalidCredentialsException When the token is unknown/expired/used.
     */
    public function resetPassword(string $token, string $newPassword): void
    {
        $errors = Validator::validate(
            ['token' => $token, 'password' => $newPassword],
            ['token' => ['required'], 'password' => ['required', ['min', self::MIN_PASSWORD_LENGTH], ['max_bytes', Validator::BCRYPT_MAX_PASSWORD_BYTES]]]
        );
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $hash = hash('sha256', $token);
        // Resolve the principal without locking the mutable reset-hash index.
        // Competing resets then serialize on the stable primary key instead
        // of deadlocking as they both remove the same secondary-index entry.
        $owner = $this->users->findByPasswordResetHash($hash);
        if ($owner === null) {
            throw new InvalidCredentialsException('This reset link is invalid or has expired. Request a new one.');
        }
        // Hash outside the lock; the token is revalidated under the row lock.
        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $this->transactional(function () use ($hash, $passwordHash, $owner): void {
            $user = $this->users->findById($owner->id, true);
            if ($user === null || $user->passwordResetHash === null || !hash_equals($user->passwordResetHash, $hash)
                || $user->passwordResetExpiresAt === null
                || strtotime($user->passwordResetExpiresAt) <= time()
                || !$this->users->consumePasswordReset($user->id, $hash, $passwordHash)) {
                throw new InvalidCredentialsException('This reset link is invalid or has expired. Request a new one.');
            }
            $this->refreshTokens->revokeAllForUser($user->id);
        });
    }

    /** Join an owning service transaction, or create one for this operation. */
    private function transactional(callable $operation): mixed
    {
        $pdo = Database::get();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $result = $operation();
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
}
