<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli-server' || getenv('LB_IMAGE_HTTP_FIXTURE') !== '1') { http_response_code(404); exit; }
require __DIR__ . '/../src/autoload.php';
final class ImageHttpPdo extends PDO {
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false { return new ImageHttpStatement(); }
}
final class ImageHttpStatement extends PDOStatement {
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool { return true; }
    public function execute(?array $params = null): bool { return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        return ['id' => 1, 'name' => 'Fixture', 'slug' => 'fixture', 'base_price' => '10', 'is_active' => 1, 'created_at' => '', 'updated_at' => ''];
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return [['sort_order' => 65535]]; }
}
(new ReflectionProperty(App\Core\Database::class, 'connection'))->setValue(null, new ImageHttpPdo());
putenv('CLOUDINARY_CLOUD_NAME='); putenv('CLOUDINARY_API_KEY='); putenv('CLOUDINARY_API_SECRET=');
$controller = (new ReflectionClass(App\Controllers\Admin\ProductsController::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($controller, 'products'))->setValue($controller, new App\Repositories\ProductRepository());
(new ReflectionProperty($controller, 'images'))->setValue($controller, new App\Repositories\ProductImageRepository());
set_error_handler(static function (int $severity, string $message): never { throw new ErrorException($message, 0, $severity); });
try {
    $controller->uploadImages(App\Core\Request::fromGlobals(), ['id' => 1]);
} catch (App\Core\ValidationException $error) {
    http_response_code(422);
    header('Content-Type: application/json');
    echo json_encode(['errors' => $error->errors()]);
} catch (RuntimeException $error) {
    // The intentionally unconfigured provider is reached only after validation.
    http_response_code(503);
    header('Content-Type: application/json');
    echo json_encode(['provider_reached' => true]);
}
