<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/autoload.php';

final class AdminUpdateFixturePdo extends PDO
{
    public int $affected = 0;
    public bool $exists = false;
    public int $reads = 0;
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_starts_with($query, 'SELECT')) $this->reads++;
        return new AdminUpdateFixtureStatement($this, $query);
    }
}
final class AdminUpdateFixtureStatement extends PDOStatement
{
    public function __construct(private AdminUpdateFixturePdo $pdo, private string $query) {}
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool { return true; }
    public function execute(?array $params = null): bool { return true; }
    public function rowCount(): int { return $this->pdo->affected; }
    public function fetchColumn(int $column = 0): mixed { return $this->pdo->exists ? 1 : false; }
}
foreach ([App\Repositories\ReviewRepository::class, App\Repositories\ContactMessageRepository::class] as $class) {
    $pdo = new AdminUpdateFixturePdo();
    $reflection = new ReflectionClass($class);
    $repo = $reflection->newInstanceWithoutConstructor();
    $reflection->getProperty('db')->setValue($repo, $pdo);
    $update = $class === App\Repositories\ReviewRepository::class
        ? static fn () => $repo->updateApproval(1, 1)
        : static fn () => $repo->markAsRead(1);
    $pdo->affected = 1;
    if (!$update() || $pdo->reads !== 0) throw new RuntimeException('Changed row must succeed.');
    $pdo->affected = 0;
    $pdo->exists = true;
    if (!$update() || $pdo->reads !== 1) throw new RuntimeException('Existing no-op must succeed.');
    $pdo->exists = false;
    if ($update() || $pdo->reads !== 2) throw new RuntimeException('Missing row must not succeed.');
}
echo "Admin update outcomes distinguish changed, unchanged and missing rows.\n";
