<?php

namespace App\Services;

use App\Core\ClientIpResolver;
use App\Core\ConflictException;
use App\Core\Database;
use App\Core\Env;
use App\Core\RateLimitException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\ValidationException;

/** New logical orders only; idempotent replays do not consume these budgets. */
final class CheckoutAbuseGuard
{
    private array $locks = [];
    private int $maximum;
    private int $attempts;
    private int $window;

    public function __construct(?int $maxUnconfirmed = null, ?int $maxAttempts = null,
        ?int $windowSeconds = null, private ?string $clientIdentifier = null)
    {
        $this->maximum = max(1, $maxUnconfirmed ?? (int) Env::get('MAX_UNCONFIRMED_ORDERS', 3));
        $this->attempts = max(1, $maxAttempts ?? (int) Env::get('ORDER_RATE_LIMIT_MAX', 10));
        $this->window = max(1, $windowSeconds ?? (int) Env::get('ORDER_RATE_LIMIT_WINDOW_SECONDS', 900));
    }

    public function assertAllowed(?int $userId, string $email, string $phone): void
    {
        $db = Database::get();
        if (!$db->inTransaction()) {
            throw new \LogicException('Checkout protection requires the owning transaction.');
        }
        $email = strtolower(trim($email));
        $digits = preg_replace('/\D/', '', $phone);
        if (strlen($digits) < 8 || strlen($digits) > 20) {
            throw new ValidationException(['phone' => 'Enter a phone number containing 8–20 digits.']);
        }
        $database = (string) $db->query('SELECT DATABASE()')->fetchColumn();
        $identities = ['email:' . $email, 'phone:' . $digits];
        if ($userId !== null) {
            $identities[] = 'user:' . $userId;
        }
        sort($identities);
        foreach ($identities as $identity) {
            $name = 'lb-checkout:' . substr(hash('sha256', $database . ':' . $identity), 0, 50);
            $lock = $db->prepare('SELECT GET_LOCK(:name, 5)');
            $lock->execute(['name' => $name]);
            if ((int) $lock->fetchColumn() !== 1) {
                throw new ConflictException('Another checkout is in progress. Please retry.');
            }
            $this->locks[] = $name;
        }
        $where = 'LOWER(email) = :email OR REGEXP_REPLACE(phone, \'[^0-9]\', \'\') = :phone';
        $parameters = ['email' => $email, 'phone' => $digits];
        if ($userId !== null) {
            $where .= ' OR user_id = :user';
            $parameters['user'] = $userId;
        }
        $stmt = $db->prepare("SELECT COUNT(*) FROM orders WHERE status = 'pending'
            AND payment_status = 'pending' AND inventory_released_at IS NULL AND ({$where})");
        $stmt->execute($parameters);
        if ((int) $stmt->fetchColumn() >= $this->maximum) {
            throw new RateLimitException('Too many unconfirmed orders. Please contact the store before ordering again.');
        }
        $client = $this->clientIdentifier ?? ClientIpResolver::resolve(Request::fromGlobals());
        $limiter = new RateLimiter('checkout_orders', $this->attempts, $this->window);
        $identifier = hash('sha256', $client);
        if (!$limiter->attempt($identifier)) {
            throw new RateLimitException('Too many order attempts. Please wait before trying again.', max(1, $limiter->getRetryAfter($identifier)));
        }
    }

    /** Called after commit/rollback; never turn a committed order into a retry. */
    public function release(): void
    {
        foreach (array_reverse($this->locks) as $name) {
            try {
                $stmt = Database::get()->prepare('SELECT RELEASE_LOCK(:name)');
                $stmt->execute(['name' => $name]);
            } catch (\Throwable) {
                // Connection closure releases its advisory locks automatically.
            }
        }
        $this->locks = [];
    }
}
