<?php

namespace App\Services;

use App\Core\Env;

/**
 * Authenticated encryption for notification payloads that carry secrets.
 *
 * Password-reset outbox rows must survive a process restart without storing a
 * usable reset token or recipient address in plaintext. The AES-256-GCM key is
 * derived from JWT_SECRET with HKDF domain separation: rotating the JWT secret
 * intentionally invalidates queued reset payloads (they then dead-letter; no
 * message is sent with a token that can no longer be validated).
 *
 * The key is derived lazily so constructing AuthService never fails on an
 * environment that does not use password reset (for example a health probe).
 */
final class NotificationSecretBox
{
    private const CIPHER = 'aes-256-gcm';
    private const PREFIX = 'v1.';
    private const AAD = 'lucebianca.notification-outbox.v1';
    private const NONCE_BYTES = 12;
    private const TAG_BYTES = 16;

    private ?string $derivedKey = null;

    /**
     * @param string|null $masterSecret Test seam. Production derives the key
     *        from JWT_SECRET when this is null.
     */
    public function __construct(private ?string $masterSecret = null)
    {
    }

    /**
     * Encrypts a UTF-8 payload into a compact, versioned envelope.
     *
     * @throws \RuntimeException When the application secret is missing or weak.
     */
    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(self::NONCE_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->key(),
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            self::AAD,
            self::TAG_BYTES
        );
        if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
            throw new \RuntimeException('Notification payload encryption failed.');
        }

        return self::PREFIX . self::base64UrlEncode($nonce . $tag . $ciphertext);
    }

    /**
     * Decrypts and authenticates an envelope produced by encrypt().
     *
     * @throws \RuntimeException When the envelope is malformed, has been
     *         tampered with, or was encrypted with a different application key.
     */
    public function decrypt(string $envelope): string
    {
        if (!str_starts_with($envelope, self::PREFIX)) {
            throw new \RuntimeException('Notification payload envelope is invalid.');
        }

        $packed = self::base64UrlDecode(substr($envelope, strlen(self::PREFIX)));
        if ($packed === null || strlen($packed) <= self::NONCE_BYTES + self::TAG_BYTES) {
            throw new \RuntimeException('Notification payload envelope is invalid.');
        }

        $nonce = substr($packed, 0, self::NONCE_BYTES);
        $tag = substr($packed, self::NONCE_BYTES, self::TAG_BYTES);
        $ciphertext = substr($packed, self::NONCE_BYTES + self::TAG_BYTES);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $this->key(),
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            self::AAD
        );
        if ($plaintext === false) {
            throw new \RuntimeException('Notification payload authentication failed.');
        }

        return $plaintext;
    }

    /**
     * Derives a dedicated 32-byte key. A short/empty JWT_SECRET fails closed
     * rather than silently using a predictable key.
     */
    private function key(): string
    {
        if ($this->derivedKey !== null) {
            return $this->derivedKey;
        }

        $secret = $this->masterSecret ?? (string) Env::get('JWT_SECRET', '');
        if (strlen($secret) < 32) {
            throw new \RuntimeException('Notification encryption is not configured.');
        }

        $this->derivedKey = hash_hkdf('sha256', $secret, 32, self::AAD);

        return $this->derivedKey;
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $value) !== 1) {
            return null;
        }
        $padded = $value . str_repeat('=', (4 - strlen($value) % 4) % 4);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
