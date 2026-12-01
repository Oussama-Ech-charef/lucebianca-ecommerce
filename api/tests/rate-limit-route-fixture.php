<?php

declare(strict_types=1);

// Test-only router: never connect to a real database or an external provider.
if (PHP_SAPI !== 'cli-server' || getenv('LB_RATE_ROUTE_FIXTURE') !== '1') { http_response_code(404); exit; }
require __DIR__ . '/../src/autoload.php';
final class RateRouteNoDatabase extends PDO {
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false { throw new RuntimeException('Unexpected database access.'); }
}
(new ReflectionProperty(App\Core\Database::class, 'connection'))->setValue(null, new RateRouteNoDatabase());
(new ReflectionProperty(App\Core\ErrorLogger::class, 'directory'))->setValue(null, getenv('RATE_LIMIT_STORAGE_DIR'));
set_error_handler(static function (int $severity, string $message): never { throw new ErrorException($message, 0, $severity); });
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/fixture/client') {
    header('Content-Type: application/json');
    echo json_encode(['remote' => $_SERVER['REMOTE_ADDR'], 'resolved' => App\Core\ClientIpResolver::resolve(App\Core\Request::fromGlobals())]);
    exit;
}
require __DIR__ . '/../routes.php';
