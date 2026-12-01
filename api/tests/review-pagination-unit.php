<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/autoload.php';

use App\Core\ValidationException;
use App\Services\ReviewCursor;

$cursor = ReviewCursor::encode('2026-10-31 12:34:56', 42);
if (ReviewCursor::decode($cursor) !== ['created_at' => '2026-10-31 12:34:56', 'id' => 42]) {
    throw new RuntimeException('Review cursor did not round trip.');
}
foreach (['', 'bad!', str_repeat('a', 129), ReviewCursor::encode('2026-02-31 12:34:56', 1), ReviewCursor::encode('2026-10-31 12:34:56', 0)] as $invalid) {
    try {
        ReviewCursor::decode($invalid);
        throw new RuntimeException('Malformed cursor was accepted.');
    } catch (ValidationException) {
        // Expected.
    }
}

final class ReviewPageFixturePdo extends PDO
{
    public string $query = '';
    public array $bindings = [];
    public array $rows = [];
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->query = $query;
        return new ReviewPageFixtureStatement($this);
    }
}
final class ReviewPageFixtureStatement extends PDOStatement
{
    public function __construct(private ReviewPageFixturePdo $pdo) {}
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool { $this->pdo->bindings[$param] = $value; return true; }
    public function execute(?array $params = null): bool { return true; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->pdo->rows; }
}
$pdo = new ReviewPageFixturePdo();
for ($id = 20; $id >= 10; $id--) $pdo->rows[] = ['id' => $id, 'created_at' => '2026-10-31 12:34:56'];
$reflection = new ReflectionClass(App\Repositories\ReviewRepository::class);
$repo = $reflection->newInstanceWithoutConstructor();
$reflection->getProperty('db')->setValue($repo, $pdo);
$page = $repo->getApprovedPage(7);
if (count($page['items']) !== 10 || ReviewCursor::decode($page['next_cursor'])['id'] !== 11
    || $pdo->bindings[':limit'] !== 11 || !str_contains($pdo->query, 'ORDER BY r.created_at DESC, r.id DESC')) {
    throw new RuntimeException('First review page was not bounded or ordered correctly.');
}
$pdo->rows = [['id' => 10, 'created_at' => '2026-10-31 12:34:56']];
$page = $repo->getApprovedPage(7, ReviewCursor::decode($cursor));
if (count($page['items']) !== 1 || $page['next_cursor'] !== null || $pdo->bindings[':before_id'] !== 42
    || !str_contains($pdo->query, 'r.created_at = :before_time_equal AND r.id < :before_id')) {
    throw new RuntimeException('Review continuation did not retain the timestamp and tie-breaker.');
}
echo "Review cursor validation, bounded pages and stable tie-break ordering passed with a fake PDO.\n";
