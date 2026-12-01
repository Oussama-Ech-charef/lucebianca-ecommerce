import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { fileURLToPath } from "node:url";

const origin = process.env.LB_REVIEW_HTTP_ORIGIN;
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin ?? "") || !process.env.JWT_SECRET?.startsWith("synthetic-review-mysql-")) throw new Error("Synthetic loopback fixture is required.");
const detail = await (await fetch(`${origin}/api/products/review-rating-fixture`)).json();
assert.equal(detail.data.reviews.length, 10);
assert.equal(detail.data.reviews_meta.total, 27);
assert.ok(detail.data.reviews_meta.next_cursor);
const empty = await (await fetch(`${origin}/api/products/review-empty-fixture`)).json();
assert.equal(empty.data.reviews.length, 0);
assert.equal(empty.data.reviews_meta.total, 0);
assert.equal(empty.data.reviews_meta.next_cursor, null);
assert.equal((await fetch(`${origin}/api/products/review-rating-fixture/reviews?before=invalid!`)).status, 422);

// Remove one review beyond the first page while traversing the same cursor.
execFileSync(process.env.LB_REVIEW_PHP, [fileURLToPath(new URL("./review-rating-mysql-fixture.php", import.meta.url)), "moderate"], { stdio: "ignore" });
let ids = detail.data.reviews.map((review) => review.id);
let cursor = detail.data.reviews_meta.next_cursor;
while (cursor) {
  const response = await fetch(`${origin}/api/products/review-rating-fixture/reviews?before=${encodeURIComponent(cursor)}`);
  assert.equal(response.status, 200);
  const page = await response.json();
  assert.ok(page.data.length <= 10);
  ids.push(...page.data.map((review) => review.id));
  cursor = page.meta.next_cursor;
}
assert.equal(ids.length, 26);
assert.equal(new Set(ids).size, 26);
assert.ok(!ids.includes(17));
assert.deepEqual(ids, [...ids].sort((a, b) => b - a), "Equal timestamps must use descending ID as a stable tie-breaker.");
console.log("MySQL review pages handle empty data, timestamp ties, moderation and cursor errors.");
