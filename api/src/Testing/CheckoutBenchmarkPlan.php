<?php

namespace App\Testing;

/** Database-free description/validation for later authorized query measurements. */
final class CheckoutBenchmarkPlan
{
    /** @return array<string,string> */
    public static function query(bool $authenticated): array
    {
        $where = 'LOWER(email) = :email OR REGEXP_REPLACE(phone, \'[^0-9]\', \'\') = :phone';
        if ($authenticated) $where .= ' OR user_id = :user';
        return ['variant' => $authenticated ? 'authenticated' : 'guest', 'sql' => "SELECT COUNT(*) FROM orders WHERE status = 'pending' AND payment_status = 'pending' AND inventory_released_at IS NULL AND ({$where})"];
    }

    /** @param array<string,mixed> $result */
    public static function assertResultShape(array $result): void
    {
        foreach (['variant','engine_version','explain','elapsed_ms','row_estimate','distribution','observations'] as $key) if (!array_key_exists($key, $result)) throw new \InvalidArgumentException("Missing benchmark result field: {$key}");
        if (!in_array($result['variant'], ['guest','authenticated'], true) || !is_numeric($result['elapsed_ms']) || !is_numeric($result['row_estimate']) || !is_array($result['distribution']) || !is_array($result['observations'])) throw new \InvalidArgumentException('Invalid benchmark result shape.');
    }
}
