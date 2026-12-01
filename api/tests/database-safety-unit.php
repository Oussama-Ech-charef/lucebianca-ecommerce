<?php
declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use App\Core\BaselineCapabilityValidator;
use App\Testing\CheckoutBenchmarkPlan;
use App\Testing\IsolatedDatabaseConfig;

$passed = 0;
$check = static function (bool $condition, string $label) use (&$passed): void { if (!$condition) throw new RuntimeException($label); $passed++; };
$throws = static function (callable $operation): bool { try { $operation(); return false; } catch (Throwable) { return true; } };
$manifest = BaselineCapabilityValidator::manifest();
$observed = ['tables' => $manifest['tables'], 'columns' => [], 'indexes' => [], 'foreign_keys' => []];
foreach ($manifest['columns'] as [$table,$column,$type,$nullable]) $observed['columns'][$table][$column] = ['type' => $type, 'nullable' => $nullable];
foreach ($manifest['indexes'] as [$table,$name,$columns,$unique]) $observed['indexes'][$table][$name] = ['columns' => $columns, 'unique' => $unique];
foreach ($manifest['foreign_keys'] as [$table,$name,$columns,$refTable,$refColumns,$deleteRule]) $observed['foreign_keys'][$table][$name] = ['columns' => $columns, 'ref_table' => $refTable, 'ref_columns' => $refColumns, 'delete_rule' => $deleteRule];
$files = [];
foreach (BaselineCapabilityValidator::requiredFiles() as $name) $files[$name] = hash('sha256', $name);

BaselineCapabilityValidator::assertValid(BaselineCapabilityValidator::RANGE, $observed, $files, ['001_initial_schema.sql' => $files['001_initial_schema.sql']]);
$check(true, 'matching metadata and history are accepted');

$cases = [];
$missingTable = $observed; array_pop($missingTable['tables']); $cases['missing table'] = $missingTable;
$missingColumn = $observed; unset($missingColumn['columns']['orders']['lookup_token']); $cases['missing column'] = $missingColumn;
$wrongType = $observed; $wrongType['columns']['orders']['lookup_token']['type'] = 'varchar(63)'; $cases['wrong type'] = $wrongType;
$unsupportedType = $observed; $unsupportedType['columns']['orders']['lookup_token']['type'] = 'geometry'; $cases['unsupported metadata representation'] = $unsupportedType;
$wrongNull = $observed; $wrongNull['columns']['orders']['lookup_token']['nullable'] = true; $cases['wrong nullability'] = $wrongNull;
$missingIndex = $observed; unset($missingIndex['indexes']['orders']['uq_orders_lookup_token']); $cases['missing unique index'] = $missingIndex;
$wrongOrder = $observed; $wrongOrder['indexes']['payment_attempts']['uq_payment_provider_reference']['columns'] = ['provider_reference','provider']; $cases['wrong composite index order'] = $wrongOrder;
$missingFk = $observed; unset($missingFk['foreign_keys']['orders']['fk_orders_coupon']); $cases['missing foreign key'] = $missingFk;
$wrongFk = $observed; $wrongFk['foreign_keys']['orders']['fk_orders_coupon']['ref_table'] = 'users'; $cases['wrong foreign key target'] = $wrongFk;
$wrongDelete = $observed; $wrongDelete['foreign_keys']['orders']['fk_orders_coupon']['delete_rule'] = 'CASCADE'; $cases['wrong ON DELETE'] = $wrongDelete;
foreach ($cases as $label => $fixture) $check($throws(static fn () => BaselineCapabilityValidator::assertValid(BaselineCapabilityValidator::RANGE, $fixture, $files, [])), $label . ' is rejected');
$check($throws(static fn () => BaselineCapabilityValidator::assertValid('001_initial_schema.sql', $observed, $files, [])), 'unknown baseline range is rejected');
$check($throws(static fn () => BaselineCapabilityValidator::assertValid(BaselineCapabilityValidator::RANGE, $observed, $files, ['001_initial_schema.sql' => str_repeat('c', 64)])), 'historical checksum mismatch is rejected');
$missingMigration = $files; unset($missingMigration['020_add_orders_inventory_released.sql']);
$check($throws(static fn () => BaselineCapabilityValidator::assertValid(BaselineCapabilityValidator::RANGE, $observed, $missingMigration, [])), 'missing historical migration file is rejected');
$pending = BaselineCapabilityValidator::pendingForRange(BaselineCapabilityValidator::RANGE, [['file' => '001', 'name' => '001_initial_schema.sql', 'checksum' => str_repeat('b', 64)], ['file' => '026', 'name' => BaselineCapabilityValidator::RANGE, 'checksum' => str_repeat('a', 64)], ['file' => '027', 'name' => '027_future.sql', 'checksum' => str_repeat('d', 64)]], ['001_initial_schema.sql' => str_repeat('b', 64)]);
$check(count($pending) === 1 && $pending[0]['name'] === BaselineCapabilityValidator::RANGE, 'valid pending detection is bounded to the claimed range');

$source = file_get_contents(__DIR__ . '/../src/Core/MigrationRunner.php');
$baselineOffset = strpos((string) $source, 'public function baseline');
$segment = substr((string) $source, $baselineOffset, 1800);
$check(strpos($segment, 'BaselineCapabilityValidator::assertValid') < strpos($segment, '$this->ensureTrackingTable()'), 'baseline validates before tracking-table mutation');

$projectRoot = dirname(__DIR__, 2); $outputRoot = $projectRoot . '/tmp/database-verification'; $createdOutputRoot = !is_dir($outputRoot); if ($createdOutputRoot) mkdir($outputRoot, 0755, true);
$environment = ['LB_VERIFY_RUN_ID' => 'run_a1', 'LB_VERIFY_DB_TRANSPORT' => 'tcp', 'LB_VERIFY_DB_HOST' => '127.0.0.1', 'LB_VERIFY_DB_PORT' => '3306', 'LB_VERIFY_DB_NAME' => 'lb_verify_run_a1', 'LB_VERIFY_DB_USER' => 'lb_verify_run_a1', 'LB_VERIFY_DB_PASS' => 'synthetic-only', 'LB_VERIFY_DB_EXPECTED_USER' => 'lb_verify_run_a1@127.0.0.1'];
$config = IsolatedDatabaseConfig::validate($environment, $outputRoot, $projectRoot);
$check($config['LB_VERIFY_OUTPUT_DIRECTORY'] === realpath($outputRoot) . DIRECTORY_SEPARATOR . 'run_a1', 'explicit isolated configuration is accepted');
foreach ([['missing field', array_diff_key($environment, ['LB_VERIFY_DB_HOST' => true])], ['wrong transport', array_replace($environment, ['LB_VERIFY_DB_TRANSPORT' => 'socket'])], ['wrong host', array_replace($environment, ['LB_VERIFY_DB_HOST' => 'localhost'])], ['wrong port', array_replace($environment, ['LB_VERIFY_DB_PORT' => '0'])], ['wrong database', array_replace($environment, ['LB_VERIFY_DB_NAME' => 'lucebianca'])], ['root account', array_replace($environment, ['LB_VERIFY_DB_USER' => 'root', 'LB_VERIFY_DB_EXPECTED_USER' => 'root@127.0.0.1'])], ['wrong expected user', array_replace($environment, ['LB_VERIFY_DB_EXPECTED_USER' => 'other@127.0.0.1'])]] as [$label,$invalid]) $check($throws(static fn () => IsolatedDatabaseConfig::validate($invalid, $outputRoot, $projectRoot)), $label . ' is rejected');
$check($throws(static fn () => IsolatedDatabaseConfig::validate($environment, sys_get_temp_dir(), $projectRoot)), 'outside-project output root is rejected');

$guest = CheckoutBenchmarkPlan::query(false); $authenticated = CheckoutBenchmarkPlan::query(true);
$check(!str_contains($guest['sql'], 'user_id = :user') && str_contains($authenticated['sql'], 'user_id = :user'), 'guest and authenticated query variants preserve application semantics');
CheckoutBenchmarkPlan::assertResultShape(['variant' => 'guest', 'engine_version' => 'synthetic', 'explain' => '{}', 'elapsed_ms' => 1.2, 'row_estimate' => 4, 'distribution' => ['pending' => 1], 'observations' => []]);
$check($throws(static fn () => CheckoutBenchmarkPlan::assertResultShape(['variant' => 'guest'])), 'incomplete benchmark result is rejected');

if ($createdOutputRoot) rmdir($outputRoot);
echo "Database safety unit checks passed: {$passed}\n";
