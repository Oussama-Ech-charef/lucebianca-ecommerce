<?php

namespace App\Testing;

/** Validates an explicit, non-connecting isolated database configuration. */
final class IsolatedDatabaseConfig
{
    /** @param array<string,string|false|null> $environment @return array<string,string> */
    public static function validate(array $environment, string $outputRoot, string $projectRoot): array
    {
        $keys = ['LB_VERIFY_RUN_ID','LB_VERIFY_DB_TRANSPORT','LB_VERIFY_DB_HOST','LB_VERIFY_DB_PORT','LB_VERIFY_DB_NAME','LB_VERIFY_DB_USER','LB_VERIFY_DB_PASS','LB_VERIFY_DB_EXPECTED_USER'];
        $out = [];
        foreach ($keys as $key) { $value = $environment[$key] ?? false; if (!is_string($value) || $value === '') throw new \InvalidArgumentException("Missing {$key}."); $out[$key] = $value; }
        if (preg_match('/^[A-Za-z0-9_]+$/D', $out['LB_VERIFY_RUN_ID']) !== 1) throw new \InvalidArgumentException('Invalid verification run ID.');
        if ($out['LB_VERIFY_DB_TRANSPORT'] !== 'tcp') throw new \InvalidArgumentException('Verification transport must be tcp.');
        if ($out['LB_VERIFY_DB_HOST'] !== '127.0.0.1') throw new \InvalidArgumentException('Verification host must be 127.0.0.1.');
        if (filter_var($out['LB_VERIFY_DB_PORT'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false) throw new \InvalidArgumentException('Invalid verification port.');
        $expectedName = 'lb_verify_' . $out['LB_VERIFY_RUN_ID'];
        if ($out['LB_VERIFY_DB_NAME'] !== $expectedName) throw new \InvalidArgumentException('Verification database name does not match the approved run ID.');
        if (!str_starts_with($out['LB_VERIFY_DB_USER'], 'lb_verify_') || strtolower($out['LB_VERIFY_DB_USER']) === 'root') throw new \InvalidArgumentException('Verification account is not allowed.');
        if ($out['LB_VERIFY_DB_EXPECTED_USER'] !== $out['LB_VERIFY_DB_USER'] . '@127.0.0.1') throw new \InvalidArgumentException('Expected authenticated account is inconsistent.');
        $root = realpath($outputRoot); $expectedRoot = realpath(rtrim($projectRoot, '/\\') . '/tmp/database-verification');
        if ($root === false || $expectedRoot === false || !is_dir($root) || $root !== $expectedRoot) throw new \InvalidArgumentException('Verification output root is unavailable or unsafe.');
        $out['LB_VERIFY_OUTPUT_DIRECTORY'] = $root . DIRECTORY_SEPARATOR . $out['LB_VERIFY_RUN_ID'];
        return $out;
    }
}
