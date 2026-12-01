<?php

namespace App\Services;

/** Owner-entered flat-garment measurements, stored as one settings value. */
final class SizeGuide
{
    public static function validate(string $value): ?string
    {
        if ($value === '') return null;
        if (strlen($value) > 20000) return 'Size guide is too large.';
        try {
            $rows = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 'Size guide must contain valid measurement rows.';
        }
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 40 || !str_starts_with(ltrim($value), '[')) {
            return 'Enter up to 40 measurement rows.';
        }
        $sizes = [];
        foreach ($rows as $row) {
            if (!is_array($row) || count($row) !== 5 || !is_string($row['size'] ?? null)
                || trim($row['size']) === '' || mb_strlen($row['size']) > 30) {
                return 'Each row needs a size name (up to 30 characters) and four measurements.';
            }
            $size = mb_strtolower(trim($row['size']));
            if (isset($sizes[$size])) return 'Each size may appear only once.';
            $sizes[$size] = true;
            foreach (['chest', 'length', 'shoulder', 'sleeve'] as $field) {
                $number = $row[$field] ?? null;
                if (!is_string($number) || !preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', $number)
                    || (float) $number <= 0 || (float) $number > 300) {
                    return 'Measurements must be greater than 0 and at most 300 cm, with up to two decimals.';
                }
            }
        }
        return null;
    }
}
