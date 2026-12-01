<?php

declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';

use App\Core\ValidationException;
use App\Services\ProductService;

$throws = static function (callable $operation): bool { try { $operation(); return false; } catch (ValidationException) { return true; } };
if ($throws(static fn () => ProductService::assertProductBoundary(['name' => [], 'variants' => [['stock_quantity' => -1]]])) === false) throw new RuntimeException('Product service accepted invalid product fields.');
if ($throws(static fn () => ProductService::assertProductBoundary(['variants' => 'not-an-array'])) === false) throw new RuntimeException('Product service accepted a non-array variants payload.');
if ($throws(static fn () => ProductService::assertVariantBoundary(['stock_quantity' => '2'], '', true)) === false) throw new RuntimeException('Product service accepted variant stock without an expectation.');
ProductService::assertProductBoundary(['name' => 'Tee', 'base_price' => '20.00', 'sale_price' => null, 'category_id' => '1', 'is_active' => true, 'variants' => [['size' => 'M', 'color' => 'Blue', 'sku' => 'TEE-M-B', 'stock_quantity' => '2']]]);
ProductService::assertVariantBoundary(['stock_quantity' => '2', 'expected_stock_quantity' => '2'], '', true);
$controller = (string) file_get_contents(__DIR__ . '/../src/Controllers/Admin/ProductsController.php');
foreach (['store', 'update'] as $method) {
    $start = strpos($controller, 'function ' . $method . '(');
    if ($start === false || !str_contains(substr($controller, $start, 300), 'ProductService::assertProductBoundary($request->all())')) throw new RuntimeException("{$method} no longer delegates product boundary validation.");
}
foreach (['storeVariant', 'updateVariant'] as $method) {
    $start = strpos($controller, 'function ' . $method . '(');
    if ($start === false || !str_contains(substr($controller, $start, 300), 'ProductService::assertVariantBoundary($request->all()')) throw new RuntimeException("{$method} no longer delegates variant boundary validation.");
}
if (str_contains($controller, 'function validateProductBoundary') || str_contains($controller, 'function validateVariantBoundary')) throw new RuntimeException('Controller retains a duplicate catalog boundary validator.');
echo "Product service catalog-boundary validation passed.\n";
