<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/autoload.php';

final class CouponFixturePdo extends PDO
{
    public bool $active = false;
    public bool $committed = false;
    public bool $rolledBack = false;
    public bool $locked = false;
    public int $writes = 0;
    public array $row = ['id' => 1, 'code' => 'TEST', 'discount_type' => 'percentage', 'discount_value' => '10.00', 'expires_at' => null, 'is_active' => 1];
    public function __construct() {}
    public function inTransaction(): bool { return $this->active; }
    public function beginTransaction(): bool { $this->active = true; return true; }
    public function commit(): bool { $this->committed = true; $this->active = false; return true; }
    public function rollBack(): bool { $this->rolledBack = true; $this->active = false; return true; }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_starts_with($query, 'SELECT')) $this->locked = $this->active && str_contains($query, 'FOR UPDATE');
        return new CouponFixtureStatement($this, $query);
    }
}
final class CouponFixtureStatement extends PDOStatement
{
    public function __construct(private CouponFixturePdo $pdo, private string $query) {}
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool { return true; }
    public function execute(?array $params = null): bool { if (str_starts_with($this->query, 'UPDATE')) $this->pdo->writes++; return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return $this->pdo->row; }
}

$pdo = new CouponFixturePdo();
$reflection = new ReflectionClass(App\Repositories\CouponRepository::class);
$repo = $reflection->newInstanceWithoutConstructor();
$reflection->getProperty('db')->setValue($repo, $pdo);
try {
    // Another editor has already changed fixed 10 to percentage 10; a stale
    // value-only edit to 200 must be rejected against this locked current row.
    $repo->update(1, ['discount_value' => '200.00']);
    throw new RuntimeException('Invalid merged coupon was accepted.');
} catch (App\Core\ValidationException) {
    if (!$pdo->locked || !$pdo->rolledBack || $pdo->writes !== 0) throw new RuntimeException('Invalid update was not rolled back under a row lock.');
}
$pdo->rolledBack = false;
$repo->update(1, ['discount_value' => '50.00']);
if (!$pdo->committed || !$pdo->locked || $pdo->writes !== 1) throw new RuntimeException('Valid coupon update did not commit under a row lock.');
echo "Coupon merged-state validation, row-lock intent and rollback passed with a fake PDO.\n";
