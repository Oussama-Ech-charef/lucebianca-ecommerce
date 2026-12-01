<?php
declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';

use App\Core\Database;
use App\Core\RateLimitException;
use App\Repositories\ReviewRepository;

// Never run these writes against the application's own database.
$expected = getenv('LB_REVIEW_SCRATCH_DIR');
if (!is_string($expected) || !str_contains(basename(rtrim($expected, '/\\')), 'lb-migration-verify-')
    || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_NAME') !== 'lucebianca') {
    throw new RuntimeException('A dedicated scratch MySQL instance is required.');
}
$db = Database::get();
$actual = (string) $db->query('SELECT @@datadir')->fetchColumn();
if (realpath($actual) === false || realpath($actual) !== realpath($expected)) throw new RuntimeException('Scratch database identity mismatch.');
$db->exec("INSERT INTO users (name, email, password_hash, email_verified) VALUES ('Test One', 'one@fixture.invalid', 'synthetic', 1), ('Test Two', 'two@fixture.invalid', 'synthetic', 1)");
$db->exec("INSERT INTO products (name, slug, base_price) VALUES ('Test One', 'fixture-one', 10), ('Test Two', 'fixture-two', 10)");
$users = $db->query("SELECT id FROM users WHERE email LIKE '%@fixture.invalid' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$products = $db->query("SELECT id FROM products WHERE slug LIKE 'fixture-%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$reviews = new ReviewRepository();
for ($i = 0; $i < 5; $i++) $reviews->createWithQuota((int) $products[0], (int) $users[0], 5, 'fixture');
$blocked = false;
try { $reviews->createWithQuota((int) $products[0], (int) $users[0], 5, 'sixth'); }
catch (RateLimitException $e) { $blocked = $e->retryAfter > 0 && $e->retryAfter <= 86400; }
if (!$blocked) throw new RuntimeException('Sixth review was not blocked with a bounded retry time.');
$reviews->createWithQuota((int) $products[1], (int) $users[0], 5, 'other product');
$reviews->createWithQuota((int) $products[0], (int) $users[1], 5, 'other user');
$db->exec('DELETE FROM reviews WHERE user_id = ' . (int) $users[0] . ' AND product_id = ' . (int) $products[0] . ' LIMIT 1');
try { $reviews->createWithQuota((int) $products[0], (int) $users[0], 5, 'deleted'); throw new RuntimeException('Deletion bypassed the quota.'); }
catch (RateLimitException) {}
$db->exec('UPDATE review_submission_events SET created_at = NOW() - INTERVAL 25 HOUR WHERE user_id = ' . (int) $users[0] . ' AND product_id = ' . (int) $products[0] . ' ORDER BY id LIMIT 1');
$reviews->createWithQuota((int) $products[0], (int) $users[0], 5, 'after 24 hours');
echo "Review quota passed on isolated MySQL: five per customer/product, rolling expiry, deletion and isolation.\n";
