<?php
namespace App\Services;

use App\Core\ValidationException;

final class CityShipping
{
    /** @return list<array{city:string,cost:string}> */
    public static function parse(string $value): array
    {
        if ($value === '') return [];
        if (strlen($value) > 64000) throw new ValidationException(['shipping_cities' => 'The city list is too large.']);
        try { $rows = json_decode($value, true, 16, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new ValidationException(['shipping_cities' => 'Enter valid city rates.']); }
        if (!is_array($rows) || !array_is_list($rows) || !str_starts_with(ltrim($value), '[') || count($rows) > 1000) {
            throw new ValidationException(['shipping_cities' => 'Enter up to 1000 city rates.']);
        }
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || count($row) !== 2 || !is_string($row['city'] ?? null)
                || trim($row['city']) === '' || mb_strlen(trim($row['city'])) > 100
                || !is_string($row['cost'] ?? null) || !preg_match('/^\d{1,4}(?:\.\d{1,2})?$/D', $row['cost'])) {
                throw new ValidationException(['shipping_cities' => 'Each city needs a name and a valid non-negative price in MAD.']);
            }
            $key = mb_strtolower(trim($row['city']));
            if (isset($seen[$key])) throw new ValidationException(['shipping_cities' => 'A city may appear only once.']);
            $seen[$key] = true;
        }
        return $rows;
    }

    public static function costCents(string $value, string $city): int
    {
        $key = mb_strtolower(trim($city));
        foreach (self::parse($value) as $row) {
            if (mb_strtolower(trim($row['city'])) === $key && $key !== '') {
                [$whole, $fraction] = array_pad(explode('.', $row['cost'], 2), 2, '');
                return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
            }
        }
        throw new ValidationException(['city' => 'Select a city with a configured delivery rate.']);
    }
}
