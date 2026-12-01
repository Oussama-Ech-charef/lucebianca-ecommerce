<?php

namespace App\Repositories;

use App\Core\Database;
use PDO;
use App\Services\ReviewCursor;
use App\Core\RateLimitException;

/**
 * ReviewRepository — review data access.
 */
final class ReviewRepository extends Repository
{
    /**
     * Create a review.
     */
    public function create(int $productId, ?int $userId, int $rating, ?string $comment): int
    {
        $stmt = $this->db->prepare("
            INSERT INTO reviews (product_id, user_id, rating, comment)
            VALUES (:product_id, :user_id, :rating, :comment)
        ");
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':rating', $rating, PDO::PARAM_INT);
        $stmt->bindValue(':comment', $comment, $comment === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();

        return (int) $this->db->lastInsertId();
    }

    /** Serialize each customer's admission and record it independently of review deletion. */
    public function createWithQuota(int $productId, int $userId, int $rating, ?string $comment): int
    {
        if ($this->db->inTransaction()) throw new \LogicException('Review submission must own its transaction.');
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare('SELECT id FROM users WHERE id = :user_id FOR UPDATE');
            $lock->execute(['user_id' => $userId]);
            if ($lock->fetchColumn() === false) throw new \RuntimeException('Customer no longer exists.');
            $delete = $this->db->prepare('DELETE FROM review_submission_events WHERE user_id = :user_id AND product_id = :product_id AND created_at <= NOW() - INTERVAL 24 HOUR');
            $delete->execute(['user_id' => $userId, 'product_id' => $productId]);
            $count = $this->db->prepare('SELECT COUNT(*) AS submissions, GREATEST(1, TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MIN(created_at), INTERVAL 24 HOUR))) AS retry_after FROM review_submission_events WHERE user_id = :user_id AND product_id = :product_id AND created_at > NOW() - INTERVAL 24 HOUR');
            $count->execute(['user_id' => $userId, 'product_id' => $productId]);
            $window = $count->fetch(PDO::FETCH_ASSOC);
            if ((int) $window['submissions'] >= 5) throw new RateLimitException('You can submit up to 5 reviews per product in 24 hours.', max(1, (int) $window['retry_after']));
            $reviewId = $this->create($productId, $userId, $rating, $comment);
            $event = $this->db->prepare('INSERT INTO review_submission_events (user_id, product_id, review_id) VALUES (:user_id, :product_id, :review_id)');
            $event->execute(['user_id' => $userId, 'product_id' => $productId, 'review_id' => $reviewId]);
            $this->db->commit();
            return $reviewId;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** @param array{created_at: string, id: int}|null $before
     *  @return array{items: array, next_cursor: string|null} */
    public function getApprovedPage(int $productId, ?array $before = null, int $limit = 10): array
    {
        $limit = max(1, min(50, $limit));
        $cursorClause = $before === null ? ''
            : ' AND (r.created_at < :before_time OR (r.created_at = :before_time_equal AND r.id < :before_id))';
        $stmt = $this->db->prepare("
            SELECT r.id, r.rating, r.comment, r.created_at,
                   u.name as user_name
            FROM reviews r
            LEFT JOIN users u ON r.user_id = u.id
            WHERE r.product_id = :product_id AND r.is_approved = 1{$cursorClause}
            ORDER BY r.created_at DESC, r.id DESC
            LIMIT :limit");
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        if ($before !== null) {
            $stmt->bindValue(':before_time', $before['created_at'], PDO::PARAM_STR);
            $stmt->bindValue(':before_time_equal', $before['created_at'], PDO::PARAM_STR);
            $stmt->bindValue(':before_id', $before['id'], PDO::PARAM_INT);
        }
        $stmt->bindValue(':limit', $limit + 1, PDO::PARAM_INT);
        $stmt->execute();
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($items) > $limit;
        if ($hasMore) array_pop($items);
        $last = $items === [] ? null : $items[count($items) - 1];
        return ['items' => $items, 'next_cursor' => $hasMore && $last !== null
            ? ReviewCursor::encode((string) $last['created_at'], (int) $last['id']) : null];
    }

    public function countApprovedByProduct(int $productId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM reviews WHERE product_id = :product_id AND is_approved = 1');
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /**
     * Get average rating for a product.
     */
    public function getAverageRating(int $productId): ?float
    {
        $stmt = $this->db->prepare("
            SELECT AVG(rating) as avg_rating
            FROM reviews
            WHERE product_id = :product_id AND is_approved = 1
        ");
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $stmt->execute();

        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result['avg_rating'] !== null ? (float) $result['avg_rating'] : null;
    }

    /**
     * Get all reviews with pagination (admin).
     */
    public function paginate(int $page, int $perPage, ?int $approvalStatus = null): array
    {
        $offset = ($page - 1) * $perPage;

        $whereClause = '';
        if ($approvalStatus !== null) {
            $whereClause = 'WHERE r.is_approved = :is_approved';
        }

        // Count total
        $countSql = "SELECT COUNT(*) FROM reviews r $whereClause";
        $stmt = $this->db->prepare($countSql);
        if ($approvalStatus !== null) {
            $stmt->bindValue(':is_approved', $approvalStatus, PDO::PARAM_INT);
        }
        $stmt->execute();
        $total = (int) $stmt->fetchColumn();

        // Fetch paginated
        $sql = "
            SELECT r.id, r.product_id, r.user_id, r.rating, r.comment,
                   r.is_approved, r.created_at,
                   p.name as product_name, p.slug as product_slug,
                   u.name as user_name
            FROM reviews r
            INNER JOIN products p ON r.product_id = p.id
            LEFT JOIN users u ON r.user_id = u.id
            $whereClause
            ORDER BY r.created_at DESC
            LIMIT :limit OFFSET :offset
        ";
        $stmt = $this->db->prepare($sql);
        if ($approvalStatus !== null) {
            $stmt->bindValue(':is_approved', $approvalStatus, PDO::PARAM_INT);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total' => $total,
        ];
    }

    /**
     * Update review approval status.
     */
    public function updateApproval(int $id, int $isApproved): bool
    {
        $stmt = $this->db->prepare("
            UPDATE reviews
            SET is_approved = :is_approved
            WHERE id = :id
        ");
        $stmt->bindValue(':is_approved', $isApproved, PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->rowCount() > 0) {
            return true;
        }
        // A no-op UPDATE may mean either already-in-state or missing.
        $exists = $this->db->prepare('SELECT 1 FROM reviews WHERE id = :id LIMIT 1');
        $exists->bindValue(':id', $id, PDO::PARAM_INT);
        $exists->execute();
        return $exists->fetchColumn() !== false;
    }

    /**
     * Delete a review.
     */
    public function delete(int $id): void
    {
        $stmt = $this->db->prepare("DELETE FROM reviews WHERE id = :id");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
    }
}
