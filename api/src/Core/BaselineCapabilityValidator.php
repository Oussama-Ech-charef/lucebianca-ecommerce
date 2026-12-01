<?php

namespace App\Core;

/** Pure, database-free comparison of an observed schema against the 026 snapshot contract. */
final class BaselineCapabilityValidator
{
    public const RANGE = '026_create_notification_outbox.sql';
    /** @var list<string> */
    private const REQUIRED_FILES = [
        '001_initial_schema.sql','002_add_refresh_tokens_table.sql','003_add_admin_refresh_tokens_table.sql','004_add_users_google_id.sql','005_add_users_email_verification.sql','006_add_reviews_table.sql','007_add_wishlist_table.sql','008_add_newsletter_table.sql','009_add_email_to_orders.sql','010_add_newsletter_status_columns.sql','011_add_sale_price_to_products.sql','012_add_product_sizes_colors_tables.sql','013_add_city_postal_to_orders.sql','014_schema_drift_repairs.sql','015_add_orders_lookup_token.sql','016_add_orders_shipping_breakdown.sql','017_add_password_reset_to_users.sql','018_add_newsletter_unsubscribe_audit.sql','019_create_schema_migrations.sql','020_add_orders_inventory_released.sql','021_add_orders_coupon_fields.sql','022_add_users_credential_version.sql','023_add_payment_attempts.sql','024_create_checkout_requests.sql','025_add_order_item_snapshots.sql','026_create_notification_outbox.sql',
    ];

    /** @return list<string> */
    public static function requiredFiles(): array
    {
        return self::REQUIRED_FILES;
    }

    /** @return array<string,mixed> */
    public static function manifest(): array
    {
        return [
            'range' => self::RANGE,
            'tables' => ['users','admins','categories','products','product_variants','product_images','orders','order_items','coupons','contact_messages','reviews','wishlist','newsletter_subscribers','settings','product_sizes','product_colors','refresh_tokens','admin_refresh_tokens','payment_attempts','checkout_requests','notification_outbox'],
            'columns' => [
                ['users','google_id','varchar(255)',true], ['users','email_verified','tinyint',false], ['users','password_reset_hash','char(64)',true], ['users','password_reset_expires_at','datetime',true], ['users','password_reset_issued_at','datetime',true], ['users','credential_version','int unsigned',false],
                ['refresh_tokens','user_id','int unsigned',false], ['refresh_tokens','token_hash','char(64)',false], ['admin_refresh_tokens','admin_id','int unsigned',false], ['admin_refresh_tokens','token_hash','char(64)',false],
                ['products','sale_price','decimal(10,2)',true], ['orders','email','varchar(255)',true], ['orders','city','varchar(100)',false], ['orders','postal_code','varchar(20)',false], ['orders','lookup_token','varchar(64)',false], ['orders','subtotal_amount','decimal(10,2)',false], ['orders','shipping_cost','decimal(10,2)',false], ['orders','coupon_id','int unsigned',true], ['orders','coupon_code','varchar(40)',true], ['orders','discount_amount','decimal(10,2)',false], ['orders','inventory_released_at','datetime',true], ['orders','payment_tracking_version','tinyint unsigned',false],
                ['newsletter_subscribers','unsubscribe_count','int unsigned',false], ['order_items','snapshot_version','tinyint unsigned',false], ['order_items','product_id_at_purchase','int unsigned',true], ['order_items','product_name_at_purchase','varchar(150)',true], ['order_items','product_slug_at_purchase','varchar(180)',true], ['order_items','sku_at_purchase','varchar(60)',true], ['order_items','size_at_purchase','varchar(10)',true], ['order_items','color_at_purchase','varchar(50)',true], ['order_items','image_url_at_purchase','varchar(500)',true],
                ['payment_attempts','order_id','int unsigned',false], ['payment_attempts','reference','varchar(80)',false], ['payment_attempts','amount','decimal(10,2)',false], ['checkout_requests','idempotency_key_hash','char(64)',false], ['checkout_requests','request_hash','char(64)',false], ['notification_outbox','dedupe_key','char(64)',false], ['notification_outbox','payload','mediumtext',true], ['notification_outbox','available_at','datetime',false],
            ],
            'indexes' => [
                ['orders','uq_orders_lookup_token',['lookup_token'],true], ['orders','idx_orders_coupon',['coupon_id'],false], ['users','uq_users_google_id',['google_id'],true], ['users','idx_users_password_reset_hash',['password_reset_hash'],false], ['payment_attempts','uq_payment_attempt_reference',['reference'],true], ['payment_attempts','uq_payment_provider_reference',['provider','provider_reference'],true], ['checkout_requests','PRIMARY',['idempotency_key_hash'],true], ['notification_outbox','uq_notification_outbox_dedupe',['dedupe_key'],true], ['notification_outbox','idx_notification_outbox_due',['status','available_at'],false], ['notification_outbox','idx_notification_outbox_lease',['status','locked_until'],false],
            ],
            'foreign_keys' => [
                ['orders','fk_orders_coupon',['coupon_id'],'coupons',['id'],'SET NULL'], ['orders','fk_orders_user',['user_id'],'users',['id'],'SET NULL'], ['order_items','fk_items_order',['order_id'],'orders',['id'],'CASCADE'], ['order_items','fk_items_variant',['product_variant_id'],'product_variants',['id'],'RESTRICT'], ['refresh_tokens','fk_refresh_tokens_user',['user_id'],'users',['id'],'CASCADE'], ['admin_refresh_tokens','fk_admin_refresh_tokens_admin',['admin_id'],'admins',['id'],'CASCADE'], ['payment_attempts','fk_payment_attempt_order',['order_id'],'orders',['id'],'CASCADE'], ['checkout_requests','fk_checkout_requests_order',['order_id'],'orders',['id'],'RESTRICT'],
            ],
            'unverifiable' => ['migration data repairs/backfills, generated lookup-token quality, password-reset secrecy, payment/checkout transactions, notification encryption/worker behavior'],
        ];
    }

    /** @param array<string,mixed> $observed @param array<string,string> $files @param array<string,string> $applied */
    public static function assertValid(string $range, array $observed, array $files, array $applied): void
    {
        if ($range !== self::RANGE || !isset($files[$range])) throw new \RuntimeException('Unsupported baseline range.');
        foreach (self::REQUIRED_FILES as $name) if (!isset($files[$name])) throw new \RuntimeException("Missing required migration file: {$name}");
        foreach ($applied as $name => $checksum) {
            if (!isset($files[$name]) || !hash_equals($files[$name], $checksum)) throw new \RuntimeException("Migration checksum mismatch: {$name}");
        }
        $manifest = self::manifest();
        $tables = array_fill_keys($observed['tables'] ?? [], true);
        foreach ($manifest['tables'] as $table) if (!isset($tables[$table])) throw new \RuntimeException("Missing required table: {$table}");
        $columns = $observed['columns'] ?? [];
        foreach ($manifest['columns'] as [$table,$column,$type,$nullable]) {
            $actual = $columns[$table][$column] ?? null;
            if (!is_array($actual)) throw new \RuntimeException("Missing required column: {$table}.{$column}");
            if (self::type((string)($actual['type'] ?? '')) !== self::type($type)) throw new \RuntimeException("Incompatible column type: {$table}.{$column}");
            if ((bool)($actual['nullable'] ?? false) !== $nullable) throw new \RuntimeException("Incompatible column nullability: {$table}.{$column}");
        }
        foreach ($manifest['indexes'] as [$table,$name,$columnsExpected,$unique]) {
            $actual = $observed['indexes'][$table][$name] ?? null;
            if (!is_array($actual) || (bool)($actual['unique'] ?? false) !== $unique || ($actual['columns'] ?? []) !== $columnsExpected) throw new \RuntimeException("Missing or incompatible index: {$table}.{$name}");
        }
        foreach ($manifest['foreign_keys'] as [$table,$name,$columnsExpected,$refTable,$refColumns,$deleteRule]) {
            $actual = $observed['foreign_keys'][$table][$name] ?? null;
            if (!is_array($actual) || ($actual['columns'] ?? []) !== $columnsExpected || ($actual['ref_table'] ?? null) !== $refTable || ($actual['ref_columns'] ?? []) !== $refColumns || strtoupper((string)($actual['delete_rule'] ?? '')) !== $deleteRule) throw new \RuntimeException("Missing or incompatible foreign key: {$table}.{$name}");
        }
    }

    /** @param list<array{file:string,name:string,checksum:string}> $files @param array<string,string> $applied @return list<array{file:string,name:string,checksum:string}> */
    public static function pendingForRange(string $range, array $files, array $applied): array
    {
        if ($range !== self::RANGE) throw new \RuntimeException('Unsupported baseline range.');
        $pending = [];
        foreach ($files as $file) {
            if (strcmp($file['name'], $range) > 0) continue;
            if (!isset($applied[$file['name']])) $pending[] = $file;
        }
        return $pending;
    }

    private static function type(string $type): string
    {
        $type = strtolower(trim(preg_replace('/\s+/', ' ', $type) ?? ''));
        return preg_replace('/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', $type) ?? $type;
    }
}
