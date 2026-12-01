<?php
declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';
use App\Core\ValidationException;
use App\Services\CityShipping;
use App\Services\OrderService;

$rates = json_encode([['city' => 'Tanger', 'cost' => '20.50'], ['city' => 'Rabat', 'cost' => '45.00']], JSON_THROW_ON_ERROR);
if (CityShipping::costCents($rates, ' tanger ') !== 2050 || CityShipping::costCents($rates, 'RABAT') !== 4500) throw new RuntimeException('City prices not matched in cents.');
foreach (['', 'Casa'] as $unknown) {
    try { CityShipping::costCents($rates, $unknown); } catch (ValidationException) { continue; }
    throw new RuntimeException('Unknown city accepted.');
}
foreach (['{}', 'not-json', '[{"city":"Tanger","cost":"-1"}]', '[{"city":"Tanger","cost":"1"},{"city":"tanger","cost":"2"}]'] as $bad) {
    try { CityShipping::parse($bad); } catch (ValidationException) { continue; }
    throw new RuntimeException('Invalid city rates accepted.');
}
$service = (new ReflectionClass(OrderService::class))->newInstanceWithoutConstructor();
$settings = ['shipping_cities' => $rates, 'free_shipping_threshold' => '100.00'];
if ($service->calculateShippingCents(9999, $settings, 'Rabat') !== 4500 || $service->calculateShippingCents(10000, $settings, 'Rabat') !== 0) throw new RuntimeException('Free shipping threshold mismatch.');
try { $service->calculateShippingCents(10000, $settings, 'Unknown'); throw new RuntimeException('Unknown city accepted above free threshold.'); } catch (ValidationException) {}
echo "City pricing, unknown cities, rate validation and free-shipping boundary passed.\n";
