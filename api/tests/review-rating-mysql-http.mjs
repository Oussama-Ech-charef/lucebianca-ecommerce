import assert from "node:assert/strict";
import { createHmac } from "node:crypto";

const origin = process.env.LB_REVIEW_HTTP_ORIGIN;
const secret = process.env.JWT_SECRET;
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin ?? "") || !secret?.startsWith("synthetic-review-mysql-")) throw new Error("Synthetic loopback fixture is required.");
const now = Math.floor(Date.now() / 1000);
const encode = (value) => Buffer.from(JSON.stringify(value)).toString("base64url");
const unsigned = `${encode({ alg: "HS256", typ: "JWT" })}.${encode({ sub: 1, role: "user", iat: now, exp: now + 3600 })}`;
const token = `${unsigned}.${createHmac("sha256", secret).update(unsigned).digest("base64url")}`;
const csrf = (await (await fetch(`${origin}/api/csrf-token`)).json()).csrf_token;
async function submit(rating, bearer = token, csrfValue = csrf) {
  return fetch(`${origin}/api/products/review-rating-fixture/reviews`, { method: "POST", headers: {
    "Content-Type": "application/json", "X-CSRF-Token": csrfValue, ...(bearer ? { Authorization: `Bearer ${bearer}` } : {}),
  }, body: JSON.stringify({ rating, comment: "synthetic review" }) });
}
assert.equal((await submit(5, "")).status, 401);
assert.equal((await submit(5, token, "invalid")).status, 403);
for (const rating of [0, 6, 4.9, "4.9", true, [], {}, "01"]) {
  const response = await submit(rating);
  assert.equal(response.status, 422, `Unexpected response for ${JSON.stringify(rating)}.`);
  assert.ok((await response.json()).errors.rating);
}
for (const rating of [1, 5]) assert.equal((await submit(rating)).status, 201);
console.log("Authenticated real-MySQL HTTP rating validation passed.");
