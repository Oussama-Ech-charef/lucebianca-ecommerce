import assert from "node:assert/strict";
import { createHmac } from "node:crypto";
import { execFileSync, spawn } from "node:child_process";
import { fileURLToPath } from "node:url";

const origin = process.env.LB_REVIEW_HTTP_ORIGIN;
const secret = process.env.JWT_SECRET;
const php = process.env.LB_REVIEW_PHP;
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin ?? "") || !secret?.startsWith("synthetic-review-mysql-") || !php) throw new Error("Synthetic fixture is required.");
const script = fileURLToPath(new URL("./review-rating-mysql-fixture.php", import.meta.url));
const seeded = JSON.parse(execFileSync(php, [script, "seed-concurrency"], { encoding: "utf8" }));
const lock = spawn(php, [script, "hold-lock"], { stdio: ["pipe", "pipe", "pipe"], windowsHide: true });
const lockReady = new Promise((resolve, reject) => {
  let data = "";
  lock.stdout.on("data", (chunk) => { data += chunk; if (data.includes("ready\n")) resolve(); });
  lock.once("error", reject);
  lock.once("exit", (code) => { if (code !== 0) reject(new Error("Lock fixture exited unexpectedly.")); });
});
await lockReady;
function submitWorker() {
  return new Promise((resolve, reject) => {
    const child = spawn(php, [script, "create-concurrent"], { stdio: ["ignore", "pipe", "pipe"], windowsHide: true });
    let out = "", err = "";
    child.stdout.on("data", (chunk) => { out += chunk; });
    child.stderr.on("data", (chunk) => { err += chunk; });
    child.once("error", reject);
    child.once("exit", (code) => code === 0 ? resolve(out.trim()) : reject(new Error(`Quota worker failed: ${err}`)));
  });
}
const workers = Array.from({ length: 8 }, submitWorker);
let waiting = 0;
try {
  for (let attempt = 0; attempt < 40; attempt++) {
    waiting = Number(execFileSync(php, [script, "waiting-count"], { encoding: "utf8" }).trim());
    if (waiting >= 2) break;
    await new Promise((resolve) => setTimeout(resolve, 100));
  }
  assert.ok(waiting >= 2, "At least two concurrent admissions must be observed waiting for the user lock.");
} finally {
  lock.stdin.end("continue\n");
}
const results = await Promise.all(workers);
assert.equal(results.filter((value) => value === "allowed").length, 5);
assert.equal(results.filter((value) => value === "limited").length, 3);
execFileSync(php, [script, "verify-concurrency"], { stdio: "ignore" });

const now = Math.floor(Date.now() / 1000);
const encode = (value) => Buffer.from(JSON.stringify(value)).toString("base64url");
const unsigned = `${encode({ alg: "HS256", typ: "JWT" })}.${encode({ sub: seeded.user_id, role: "user", iat: now, exp: now + 3600 })}`;
const token = `${unsigned}.${createHmac("sha256", secret).update(unsigned).digest("base64url")}`;
const csrf = (await (await fetch(`${origin}/api/csrf-token`)).json()).csrf_token;
const response = await fetch(`${origin}/api/products/review-quota-fixture/reviews`, { method: "POST", headers: {
  "Content-Type": "application/json", "X-CSRF-Token": csrf, Authorization: `Bearer ${token}`,
}, body: JSON.stringify({ rating: 5, comment: "quota fixture" }) });
assert.equal(response.status, 429);
assert.ok(Number(response.headers.get("retry-after")) > 0);
execFileSync(php, [script, "verify-concurrency"], { stdio: "ignore" });
console.log("MySQL concurrent review quota admitted five, rejected three and enforced HTTP 429.");
