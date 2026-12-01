<?php
declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';
use App\Core\Database;
use App\Core\QuoteChangedException;
use App\Core\ValidationException;
use App\Services\OrderService;

$expected = getenv('LB_REVIEW_SCRATCH_DIR');
if (!is_string($expected) || !str_contains(basename(rtrim($expected, '/\\')), 'lb-migration-verify-')
    || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_NAME') !== 'lucebianca') throw new RuntimeException('A dedicated scratch MySQL instance is required.');
$db = Database::get();
$actual = (string) $db->query('SELECT @@datadir')->fetchColumn();
if (realpath($actual) === false || realpath($actual) !== realpath($expected)) throw new RuntimeException('Scratch database identity mismatch.');
$setting = $db->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
$set = static function (string $key, string $value) use ($setting): void { $setting->execute([$key, $value]); };
$set('shipping_cities', '[{"city":"Tanger","cost":"20.00"},{"city":"Rabat","cost":"45.00"}]');
$set('free_shipping_threshold', '0');
$set('payment_cod_enabled', '1');
$set('notify_customer_order_confirmation', '0');
$set('notify_admin_new_order', '0');
$set('notify_admin_low_stock', '0');
$db->exec("INSERT INTO products (name, slug, base_price) VALUES ('Shipping fixture', 'shipping-fixture', '100.00')");
$product = (int) $db->lastInsertId();
$db->prepare("INSERT INTO product_variants (product_id, size, color, sku, stock_quantity) VALUES (?, 'M', 'Black', 'shipping-fixture', 10)")->execute([$product]);
$variant = (int) $db->lastInsertId();
$lines = [['variant_id' => $variant, 'quantity' => 1]];
$service = new OrderService();
$tanger = $service->validateCart($lines, null, 'Tanger')['quote'];
$rabat = $service->validateCart($lines, null, 'Rabat')['quote'];
if ($tanger['shipping_cost'] !== '20.00' || $rabat['shipping_cost'] !== '45.00') throw new RuntimeException('Quote did not use the selected city.');
try { $service->validateCart($lines, null, 'Unknown'); throw new RuntimeException('Unknown city was quoted.'); } catch (ValidationException) {}
$set('shipping_cities', '[{"city":"Tanger","cost":"25.00"},{"city":"Rabat","cost":"45.00"}]');
$key = 'city-fixture-1234567890';
try {
    $service->placeOrder('Fixture Buyer', '0600000000', 'buyer@fixture.invalid', 'Test address', 'Tanger', '90000', 'cod', $lines, null, null, $key, $tanger);
    throw new RuntimeException('Changed city rate did not require review.');
} catch (QuoteChangedException $e) {
    if ($e->quote['shipping_cost'] !== '25.00') throw new RuntimeException('Replacement quote has incorrect shipping.');
    $updated = $e->quote;
}
$order = $service->placeOrder('Fixture Buyer', '0600000000', 'buyer@fixture.invalid', 'Test address', 'Tanger', '90000', 'cod', $lines, null, null, $key, $updated);
if ($order->shippingCost !== '25.00' || $order->city !== 'Tanger') throw new RuntimeException('Committed order has an incorrect city rate.');
echo "City checkout passed on isolated MySQL: quote, unknown city, price change and committed rate.\n";
