<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli-server' || getenv('LB_REVIEW_HTTP_FIXTURE') !== '1') { http_response_code(404); exit; }
require __DIR__ . '/../src/autoload.php';
putenv('JWT_SECRET=synthetic-review-fixture-secret-for-tests-123456789');
final class ReviewHttpPdo extends PDO {
    private bool $transaction = false;
    public static int $savedRating = 0;
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false { return new ReviewHttpStatement($query); }
    public function inTransaction(): bool { return $this->transaction; }
    public function beginTransaction(): bool { return $this->transaction = true; }
    public function commit(): bool { $this->transaction = false; return true; }
    public function rollBack(): bool { $this->transaction = false; return true; }
    public function lastInsertId(?string $name = null): string|false { return (string) (100 + self::$savedRating); }
}
final class ReviewHttpStatement extends PDOStatement {
    public function __construct(private string $query) {}
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool {
        if (str_contains($this->query, 'INSERT INTO reviews') && $param === ':rating') {
            if (!is_int($value) || $type !== PDO::PARAM_INT || $value < 1 || $value > 5) throw new RuntimeException('Invalid rating binding.');
            ReviewHttpPdo::$savedRating = $value;
        }
        return true;
    }
    public function execute(?array $params = null): bool { return true; }
    public function closeCursor(): bool { return true; }
    public function fetchColumn(int $column = 0): mixed { return str_contains($this->query, 'credential_version') ? 0 : 1; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        if (str_contains($this->query, 'FROM products')) return ['id' => 1, 'name' => 'Fixture', 'slug' => 'fixture', 'base_price' => '10', 'is_active' => 1, 'created_at' => '', 'updated_at' => ''];
        if (str_contains($this->query, 'FROM users')) return ['id' => 1, 'name' => 'Fixture', 'email' => 'fixture@example.invalid', 'password_hash' => 'synthetic', 'created_at' => '', 'email_verified' => 1];
        if (str_contains($this->query, 'review_submission_events')) return ['submissions' => 0, 'retry_after' => 1];
        throw new RuntimeException('Unexpected fixture query.');
    }
}
(new ReflectionProperty(App\Core\Database::class, 'connection'))->setValue(null, new ReviewHttpPdo());
set_error_handler(static function (int $severity, string $message): never { throw new ErrorException($message, 0, $severity); });
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/fixture/token') {
    header('Content-Type: application/json');
    echo json_encode(['token' => App\Core\Auth::issue(1, 'user', 3600), 'csrf' => App\Core\CsrfProtection::generateToken()]);
    exit;
}
$request = App\Core\Request::fromGlobals();
(new App\Core\CsrfMiddleware())->handle($request);
(new App\Controllers\ReviewController())->store($request, ['slug' => 'fixture']);
