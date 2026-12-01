<?php

namespace App\Services;

use App\Core\ValidationException;
use App\Core\Validator;

/** Validate multipart image order against SMALLINT UNSIGNED before uploading. */
final class ImageSortOrder
{
    /** @return list<int> */
    public static function resolve(mixed $input, int $count, int $base): array
    {
        if ($input !== null && !is_array($input)) {
            throw new ValidationException(['sort_order' => 'Sort order must be an array.']);
        }
        $values = $input ?? [];
        $result = [];
        for ($index = 0; $index < $count; $index++) {
            $value = array_key_exists($index, $values) ? $values[$index] : $base + 1 + $index;
            if (!Validator::nonNegativeIntegerBetween($value, 0, 65535)) {
                throw new ValidationException(["sort_order.{$index}" => 'Sort order must be a whole number from 0 to 65535.']);
            }
            $result[] = (int) $value;
        }
        return $result;
    }
}
