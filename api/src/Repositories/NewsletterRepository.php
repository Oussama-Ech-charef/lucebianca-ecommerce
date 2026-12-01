<?php

namespace App\Repositories;

use PDO;

/**
 * NewsletterRepository — newsletter subscriber data access.
 */
final class NewsletterRepository extends Repository
{
    /**
     * Subscribe an email to newsletter.
     *
     * @return bool True if subscribed, false if already subscribed
     */
    public function subscribe(string $email): bool
    {
        try {
            $stmt = $this->db->prepare("
                INSERT INTO newsletter_subscribers (email, is_active, subscribed_at)
                VALUES (:email, 1, NOW())
            ");
            $stmt->bindValue(':email', $email, PDO::PARAM_STR);
            $stmt->execute();
            return true;
        } catch (\PDOException $e) {
            // Duplicate email - reactivate if inactive
            if ($e->getCode() === '23000') {
                $stmt = $this->db->prepare("
                    UPDATE newsletter_subscribers
                    SET is_active = 1, subscribed_at = NOW(), unsubscribed_at = NULL
                    WHERE email = :email AND is_active = 0
                ");
                $stmt->bindValue(':email', $email, PDO::PARAM_STR);
                $stmt->execute();
                return $stmt->rowCount() > 0;
            }
            throw $e;
        }
    }

    /**
     * Unsubscribe an email. Restores nothing else; the audit counter records
     * every effective unsubscribe (repeated calls on an inactive address are
     * no-ops and do not increment).
     */
    public function unsubscribe(string $email): bool
    {
        $stmt = $this->db->prepare("
            UPDATE newsletter_subscribers
            SET is_active = 0, unsubscribed_at = NOW(), unsubscribe_count = unsubscribe_count + 1
            WHERE email = :email AND is_active = 1
        ");
        $stmt->bindValue(':email', $email, PDO::PARAM_STR);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    /**
     * Check if email is subscribed.
     */
    public function isSubscribed(string $email): bool
    {
        $stmt = $this->db->prepare("
            SELECT COUNT(*) FROM newsletter_subscribers
            WHERE email = :email AND is_active = 1
        ");
        $stmt->bindValue(':email', $email, PDO::PARAM_STR);
        $stmt->execute();

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * Get all active subscribers.
     */
    public function getActiveSubscribers(): array
    {
        $stmt = $this->db->prepare("
            SELECT email, subscribed_at
            FROM newsletter_subscribers
            WHERE is_active = 1
            ORDER BY subscribed_at DESC
        ");
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Count active newsletter subscribers.
     */
    public function countActiveSubscribers(): int
    {
        $stmt = $this->db->prepare("
            SELECT COUNT(*) FROM newsletter_subscribers WHERE is_active = 1
        ");
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /**
     * Get recent active newsletter subscribers.
     *
     * @return array<int, array{id: int, email: string, subscribed_at: string}>
     */
    public function getRecentSubscribers(int $limit = 50): array
    {
        $bounded = max(1, min(200, $limit));
        $stmt = $this->db->prepare("
            SELECT id, email, subscribed_at
            FROM newsletter_subscribers
            WHERE is_active = 1
            ORDER BY subscribed_at DESC
            LIMIT :limit
        ");
        $stmt->bindValue(':limit', $bounded, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Paginate active newsletter subscribers.
     *
     * @return array{items: array<int, array{id: int, email: string, subscribed_at: string}>, total: int}
     */
    public function paginateActiveSubscribers(int $page = 1, int $perPage = 20): array
    {
        $safePage = max(1, $page);
        $safePerPage = max(1, min(100, $perPage));
        $offset = ($safePage - 1) * $safePerPage;

        $total = $this->countActiveSubscribers();

        $stmt = $this->db->prepare("
            SELECT id, email, subscribed_at
            FROM newsletter_subscribers
            WHERE is_active = 1
            ORDER BY subscribed_at DESC, id DESC
            LIMIT :limit OFFSET :offset
        ");
        $stmt->bindValue(':limit', $safePerPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total' => $total,
        ];
    }
}
