<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/autoload.php';

final class ImagePreflightPdo extends PDO {
    public int $imageReads = 0;
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return new ImagePreflightStatement($this, $query);
    }
}
final class ImagePreflightStatement extends PDOStatement {
    public function __construct(private ImagePreflightPdo $pdo, private string $query) {}
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool { return true; }
    public function execute(?array $params = null): bool { return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        return ['id' => 1, 'name' => 'Fixture', 'slug' => 'fixture', 'base_price' => '10', 'is_active' => 1, 'created_at' => '', 'updated_at' => ''];
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        $this->pdo->imageReads++;
        return [['sort_order' => 65535]];
    }
}
$pdo = new ImagePreflightPdo();
(new ReflectionProperty(App\Core\Database::class, 'connection'))->setValue(null, $pdo);
$controller = (new ReflectionClass(App\Controllers\Admin\ProductsController::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($controller, 'products'))->setValue($controller, new App\Repositories\ProductRepository());
(new ReflectionProperty($controller, 'images'))->setValue($controller, new App\Repositories\ProductImageRepository());
// Missing credentials ensure a mistakenly reached provider constructor fails without network access.
putenv('CLOUDINARY_CLOUD_NAME='); putenv('CLOUDINARY_API_KEY='); putenv('CLOUDINARY_API_SECRET=');
$image = realpath(__DIR__ . '/../resources/invoice-logo.png');
if ($image === false) throw new RuntimeException('Image fixture missing.');
$files = ['images' => ['name' => 'fixture.png', 'type' => 'image/png', 'tmp_name' => $image, 'error' => UPLOAD_ERR_OK, 'size' => filesize($image)]];
foreach ([[], ['sort_order' => ['65536']], ['sort_order' => ['1.5']]] as $query) {
    $request = new App\Core\Request('POST', '/fixture', $query, [], [], $files);
    try { $controller->uploadImages($request, ['id' => 1]); throw new LogicException('Invalid order was accepted.'); }
    catch (App\Core\ValidationException $error) {
        if (!isset($error->errors()['sort_order.0'])) throw $error;
    }
}
if ($pdo->imageReads !== 3) throw new RuntimeException('Expected current image order to be read for every preflight.');
echo "Invalid and overflowing upload sort orders fail before Cloudinary construction.\n";
