<?php

namespace App\Repositories;

use App\Models\User;

/**
 * UserRepository — database access for customer accounts.
 *
 * Registration / login logic (hashing, verification) lives in
 * App\Services\AuthService — this class never touches passwords beyond
 * storing/reading the hash.
 */
final class UserRepository extends Repository
{
    /**
     * Finds a user by primary key (used after insert to load the fresh row).
     */
    public function findById(int $id, bool $forUpdate = false): ?User
    {
        $stmt = $this->db->prepare('SELECT * FROM users WHERE id = :id LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->bindValue(':id', $id, \PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch();

        return $row === false ? null : User::fromRow($row);
    }

    /**
     * Finds a user by email (used by login + Google OAuth matching).
     */
    public function findByEmail(string $email, bool $forUpdate = false): ?User
    {
        $stmt = $this->db->prepare('SELECT * FROM users WHERE email = :email LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->bindValue(':email', $email);
        $stmt->execute();

        $row = $stmt->fetch();

        return $row === false ? null : User::fromRow($row);
    }

    /**
     * Finds a user by their Google account id (Google OAuth re-login).
     */
    public function findByGoogleId(string $googleId, bool $forUpdate = false): ?User
    {
        $stmt = $this->db->prepare('SELECT * FROM users WHERE google_id = :google_id LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->bindValue(':google_id', $googleId);
        $stmt->execute();

        $row = $stmt->fetch();

        return $row === false ? null : User::fromRow($row);
    }

    /**
     * Finds a user by their pending email-verification token.
     */
    public function findByEmailVerificationToken(string $token): ?User
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM users WHERE email_verification_token = :token LIMIT 1'
        );
        $stmt->bindValue(':token', $token);
        $stmt->execute();

        $row = $stmt->fetch();

        return $row === false ? null : User::fromRow($row);
    }

    /**
     * Creates a user. Returns the new record's auto-increment id.
     *
     * @param string      $name         Display name.
     * @param string      $email        Unique email address.
     * @param string      $passwordHash Already hashed with password_hash().
     * @param string|null $phone        Optional phone number.
     * @param string|null $googleId     Google account id (null = email/password).
     * @param bool        $emailVerified True when the email is already proven
     *                                   (Google accounts — Google verifies the
     *                                   address before we trust it).
     */
    public function create(
        string $name,
        string $email,
        string $passwordHash,
        ?string $phone = null,
        ?string $googleId = null,
        bool $emailVerified = false
    ): int {
        $stmt = $this->db->prepare(
            'INSERT INTO users (name, email, password_hash, phone, google_id, email_verified)
             VALUES (:name, :email, :hash, :phone, :google_id, :email_verified)'
        );
        $stmt->bindValue(':name', $name);
        $stmt->bindValue(':email', $email);
        $stmt->bindValue(':hash', $passwordHash);
        $stmt->bindValue(':phone', $phone);
        $stmt->bindValue(':google_id', $googleId);
        $stmt->bindValue(':email_verified', $emailVerified ? 1 : 0, \PDO::PARAM_INT);
        $stmt->execute();

        return (int) $this->db->lastInsertId();
    }

    /**
     * Stores a fresh verification token + expiry for a user (single-use,
     * overwrites any previously pending token).
     */
    public function setEmailVerification(int $userId, string $token, string $expiresAt): void
    {
        $stmt = $this->db->prepare(
            'UPDATE users
                SET email_verification_token = :token,
                    email_verification_expires_at = :expires_at
              WHERE id = :id'
        );
        $stmt->bindValue(':token', $token);
        $stmt->bindValue(':expires_at', $expiresAt);
        $stmt->bindValue(':id', $userId, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Marks a user's email verified and clears their verification token
     * (single-use: the same link can never be replayed).
     */
    public function markEmailVerified(int $userId): void
    {
        $stmt = $this->db->prepare(
            'UPDATE users
                SET email_verified = 1,
                    email_verification_token = NULL,
                    email_verification_expires_at = NULL
              WHERE id = :id'
        );
        $stmt->bindValue(':id', $userId, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Attaches a Google identity after the service proves both the current
     * customer session and provider identity while holding this user's lock.
     */
    public function linkGoogle(int $userId, string $googleId): void
    {
        $stmt = $this->db->prepare(
            'UPDATE users
                SET google_id = :google_id,
                    email_verified = 1,
                    email_verification_token = NULL,
                    email_verification_expires_at = NULL
              WHERE id = :id AND google_id IS NULL'
        );
        $stmt->bindValue(':google_id', $googleId);
        $stmt->bindValue(':id', $userId, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Finds a user by their password-reset token hash (single-use lookup).
     */
    public function findByPasswordResetHash(string $hash, bool $forUpdate = false): ?User
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM users WHERE password_reset_hash = :hash LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $stmt->bindValue(':hash', $hash);
        $stmt->execute();

        $row = $stmt->fetch();

        return $row === false ? null : User::fromRow($row);
    }

    /**
     * Stores a fresh password-reset hash, expiry and issue time. The issue time
     * is the recipient-cooldown anchor; all three values move together so a
     * crash can never leave a token without its cooldown.
     */
    public function setPasswordReset(int $userId, string $hash, string $expiresAt, string $issuedAt): void
    {
        $stmt = $this->db->prepare(
            'UPDATE users
                SET password_reset_hash = :hash,
                    password_reset_expires_at = :expires_at,
                    password_reset_issued_at = :issued_at
              WHERE id = :id'
        );
        $stmt->bindValue(':hash', $hash);
        $stmt->bindValue(':expires_at', $expiresAt);
        $stmt->bindValue(':issued_at', $issuedAt);
        $stmt->bindValue(':id', $userId, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Clears a password-reset token (single-use invalidation on success).
     */
    public function clearPasswordReset(int $userId): void
    {
        $stmt = $this->db->prepare(
            'UPDATE users
                SET password_reset_hash = NULL,
                    password_reset_expires_at = NULL
              WHERE id = :id'
        );
        $stmt->bindValue(':id', $userId, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Updates a user's password hash (revokes reset token implicitly via
     * clearPasswordReset in the service layer).
     */
    public function updatePasswordHash(int $userId, string $hash): void
    {
        $stmt = $this->db->prepare(
            'UPDATE users SET password_hash = :hash WHERE id = :id'
        );
        $stmt->bindValue(':hash', $hash);
        $stmt->bindValue(':id', $userId, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /** Consumes a locked reset token while advancing the access-token epoch. */
    public function consumePasswordReset(int $userId, string $resetHash, string $passwordHash): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE users
                SET password_hash = :password_hash,
                    password_reset_hash = NULL,
                    password_reset_expires_at = NULL,
                    credential_version = credential_version + 1
              WHERE id = :id AND password_reset_hash = :reset_hash'
        );
        $stmt->bindValue(':password_hash', $passwordHash);
        $stmt->bindValue(':reset_hash', $resetHash);
        $stmt->bindValue(':id', $userId, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() === 1;
    }

    /**
     * Paginate users ordered by creation date descending.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function paginate(int $page, int $perPage): array
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM users');
        $stmt->execute();
        $total = (int) $stmt->fetchColumn();

        $offset = ($page - 1) * $perPage;
        $stmt = $this->db->prepare('
            SELECT id, name, email, phone, email_verified, created_at
            FROM users
            ORDER BY created_at DESC
            LIMIT :limit OFFSET :offset
        ');
        $stmt->bindValue(':limit', $perPage, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $items[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'email' => $row['email'],
                'phone' => $row['phone'],
                'email_verified' => (int) $row['email_verified'],
                'created_at' => $row['created_at'],
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Get total count of users.
     */
    public function countAll(): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM users');
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }
}
