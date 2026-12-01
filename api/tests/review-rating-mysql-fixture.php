<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(1);
require __DIR__ . '/../src/autoload.php';
$expected = getenv('LB_REVIEW_SCRATCH_DIR');
if (!is_string($expected) || !str_starts_with(basename(rtrim($expected, '/\\')), 'lb-migration-verify-')
    || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_NAME') !== 'lucebianca') {
    throw new RuntimeException('A dedicated scratch MySQL instance is required.');
}
$db = App\Core\Database::get();
$actual = (string) $db->query('SELECT @@datadir')->fetchColumn();
if (realpath($actual) === false || realpath($actual) !== realpath($expected)) throw new RuntimeException('Scratch database identity mismatch.');
if ($argv[1] === 'seed') {
    $db->exec("INSERT INTO users (name,email,password_hash,email_verified) VALUES ('Fixture','rating@fixture.invalid','synthetic',1)");
    $db->exec("INSERT INTO products (name,slug,base_price) VALUES ('Fixture','review-rating-fixture',10)");
    echo "Scratch review fixtures seeded.\n";
} elseif ($argv[1] === 'verify') {
    $row = $db->query("SELECT COUNT(*) AS n, MIN(rating) AS lo, MAX(rating) AS hi, SUM(rating) AS total FROM reviews")->fetch();
    if ((int) $row['n'] !== 2 || (int) $row['lo'] !== 1 || (int) $row['hi'] !== 5 || (int) $row['total'] !== 6) {
        throw new RuntimeException('Stored review ratings do not match accepted input.');
    }
    $db->exec('UPDATE reviews SET is_approved = 1');
    $repo = new App\Repositories\ReviewRepository();
    if ($repo->countApprovedByProduct(1) !== 2 || abs((float) $repo->getAverageRating(1) - 3.0) > 0.0001) {
        throw new RuntimeException('Approved review aggregate mismatch.');
    }
    echo "MySQL stored ratings and approved aggregates passed.\n";
} elseif ($argv[1] === 'seed-pagination') {
    $db->exec("INSERT INTO products (name,slug,base_price) VALUES ('Empty fixture','review-empty-fixture',10)");
    $insert = $db->prepare('INSERT INTO reviews (product_id,user_id,rating,comment,is_approved,created_at) VALUES (1,1,?, ?,1,?)');
    for ($i = 0; $i < 25; $i++) $insert->execute([($i % 5) + 1, 'pagination fixture', '2026-01-01 12:00:00']);
    $db->exec("UPDATE reviews SET created_at = '2026-01-01 12:00:00' WHERE product_id = 1");
    echo "Scratch pagination fixtures seeded.\n";
} elseif ($argv[1] === 'moderate') {
    if ($db->exec('UPDATE reviews SET is_approved = 0 WHERE id = 17 AND product_id = 1') !== 1) throw new RuntimeException('Fixture moderation failed.');
} elseif ($argv[1] === 'seed-concurrency') {
    $db->exec("INSERT INTO users (name,email,password_hash,email_verified) VALUES ('Quota fixture','quota@fixture.invalid','synthetic',1)");
    $userId = (int) $db->lastInsertId();
    $db->exec("INSERT INTO products (name,slug,base_price) VALUES ('Quota fixture','review-quota-fixture',10)");
    echo json_encode(['user_id' => $userId, 'product_id' => (int) $db->lastInsertId()]), "\n";
} elseif ($argv[1] === 'hold-lock') {
    $db->beginTransaction();
    $db->query("SELECT id FROM users WHERE email = 'quota@fixture.invalid' FOR UPDATE")->fetchColumn();
    echo "ready\n"; fflush(STDOUT);
    if (trim((string) fgets(STDIN)) !== 'continue') throw new RuntimeException('Fixture lock synchronization failed.');
    $db->commit();
} elseif ($argv[1] === 'waiting-count') {
    $count = $db->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT' AND trx_query LIKE '%SELECT id FROM users%FOR UPDATE%'")->fetchColumn();
    echo (int) $count, "\n";
} elseif ($argv[1] === 'create-concurrent') {
    $userId = (int) $db->query("SELECT id FROM users WHERE email = 'quota@fixture.invalid'")->fetchColumn();
    $productId = (int) $db->query("SELECT id FROM products WHERE slug = 'review-quota-fixture'")->fetchColumn();
    try { (new App\Repositories\ReviewRepository())->createWithQuota($productId, $userId, 5, 'concurrent fixture'); echo "allowed\n"; }
    catch (App\Core\RateLimitException) { echo "limited\n"; }
} elseif ($argv[1] === 'verify-concurrency') {
    $result = $db->query("SELECT COUNT(*) AS n FROM reviews r JOIN users u ON u.id=r.user_id WHERE u.email='quota@fixture.invalid'")->fetch();
    $events = $db->query("SELECT COUNT(*) FROM review_submission_events e JOIN users u ON u.id=e.user_id WHERE u.email='quota@fixture.invalid'")->fetchColumn();
    if ((int) $result['n'] !== 5 || (int) $events !== 5) throw new RuntimeException('Quota concurrency persisted unexpected counts.');
    echo "Concurrent quota database counts passed.\n";
} else { throw new InvalidArgumentException('Unknown fixture operation.'); }
