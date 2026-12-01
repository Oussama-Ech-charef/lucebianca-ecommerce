<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

final class SettingsFixturePdo extends PDO
{
    public bool $active = false;
    public string $sql = '';
    public array $bindings = [];

    public function __construct() {}
    public function inTransaction(): bool { return $this->active; }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->sql = $query;
        $this->bindings = [];
        return new SettingsFixtureStatement($this);
    }
}

final class SettingsFixtureStatement extends PDOStatement
{
    private int $index = 0;
    public function __construct(private SettingsFixturePdo $pdo) {}
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->pdo->bindings[$param] = $value;
        return true;
    }
    public function execute(?array $params = null): bool { return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $rows = [['key' => 'payment_cod_enabled', 'value' => '1'], ['key' => 'shipping_cost', 'value' => '30.00']];
        return $rows[$this->index++] ?? false;
    }
}

$pdo = new SettingsFixturePdo();
$reflection = new ReflectionClass(App\Repositories\SettingsRepository::class);
$repository = $reflection->newInstanceWithoutConstructor();
$reflection->getProperty('db')->setValue($repository, $pdo);

try {
    $repository->getMultiple(['shipping_cost'], true);
    throw new RuntimeException('Locking read was accepted without a transaction.');
} catch (LogicException) {
    if ($pdo->sql !== '') throw new RuntimeException('Query prepared before transaction guard.');
}

$pdo->active = true;
$values = $repository->getMultiple(['shipping_cost', 'payment_cod_enabled', 'shipping_cost'], true);
if (!str_contains($pdo->sql, 'LOCK IN SHARE MODE') || str_contains($pdo->sql, 'FOR UPDATE')) {
    throw new RuntimeException('Checkout settings read is not a shared locking read.');
}
if ($pdo->bindings !== [1 => 'payment_cod_enabled', 2 => 'shipping_cost']) {
    throw new RuntimeException('Settings keys were not deduplicated and ordered.');
}
if ($values !== ['payment_cod_enabled' => '1', 'shipping_cost' => '30.00']) {
    throw new RuntimeException('Settings values changed during shared read.');
}

$pdo->active = false;
$repository->getMultiple(['shipping_cost']);
if (str_contains($pdo->sql, 'LOCK IN SHARE MODE') || str_contains($pdo->sql, 'FOR UPDATE')) {
    throw new RuntimeException('Ordinary settings read unexpectedly locks rows.');
}
echo "Settings reads use ordered shared locks only within an active transaction.\n";
