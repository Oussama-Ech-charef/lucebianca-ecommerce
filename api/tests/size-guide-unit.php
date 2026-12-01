<?php
declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';

use App\Services\SizeGuide;

$row = ['size' => 'M', 'chest' => '52.5', 'length' => '71', 'shoulder' => '48', 'sleeve' => '23'];
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
foreach (['', '[]', json_encode([$row])] as $value) $check(SizeGuide::validate($value) === null, 'Valid owner measurements rejected.');
foreach (['{}', 'null', '[', json_encode([$row, $row]), json_encode([array_replace($row, ['chest' => '-2'])]),
    json_encode([array_replace($row, ['size' => ''])]), json_encode([array_replace($row, ['chest' => '301'])]),
    json_encode([array_replace($row, ['length' => []])]), json_encode([array_replace($row, ['sleeve' => '0'])]),
    json_encode(array_fill(0, 41, $row))] as $value) {
    $check(SizeGuide::validate($value) !== null, 'Invalid size guide accepted: ' . $value);
}
echo "Size guide accepts owner measurements and rejects malformed, duplicate and out-of-range rows.\n";
