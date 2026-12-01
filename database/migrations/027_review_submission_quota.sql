-- Durable rolling 24-hour per-customer, per-product review admission history.
-- Applied before deploying code using the quota. Historical migrations remain unchanged.
USE lucebianca;
CREATE TABLE IF NOT EXISTS review_submission_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    review_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_review_submission_review (review_id),
    KEY idx_review_submission_window (user_id, product_id, created_at),
    CONSTRAINT fk_review_submission_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_review_submission_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preserve current-window admissions when introducing the limit. No FK to
-- reviews: admin deletion of a review does not grant an extra submission.
INSERT IGNORE INTO review_submission_events (user_id, product_id, review_id, created_at)
SELECT user_id, product_id, id, created_at FROM reviews
WHERE user_id IS NOT NULL AND created_at > NOW() - INTERVAL 24 HOUR;
