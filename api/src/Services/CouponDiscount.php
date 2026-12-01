<?php

namespace App\Services;

use App\Core\ValidationException;

/** Validate the complete coupon type/value pair before persistence. */
final class CouponDiscount
{
    public static function validate(string $type, string $value): void
    {
        if (!in_array($type, ['percentage', 'fixed'], true)) {
            throw new ValidationException(['discount_type' => 'Discount type must be "percentage" or "fixed".']);
        }
        if (preg_match('/\A\d{1,8}(?:\.\d{1,2})?\z/D', $value) !== 1 || (float) $value <= 0) {
            throw new ValidationException(['discount_value' => 'Discount value must be a positive amount with at most 2 decimals.']);
        }
        if ($type === 'percentage' && (float) $value > 100) {
            throw new ValidationException(['discount_value' => 'Percentage discounts cannot exceed 100.']);
        }
    }
}
