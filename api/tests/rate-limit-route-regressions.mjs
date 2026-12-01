import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { createHash } from "node:crypto";
import { mkdtemp, readFile, readdir, rmdir, unlink } from "node:fs/promises";
import { createServer } from "node:net";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { fileURLToPath } from "node:url";

const fixture = fileURLToPath(new URL("./rate-limit-route-fixture.php", import.meta.url));
const directory = await mkdtemp(join(tmpdir(), "lb-rate-routes-"));
const socket = createServer();
await new Promise((resolve, reject) => { socket.once("error", reject); socket.listen(0, "127.0.0.1", resolve); });
const port = socket.address().port;
await new Promise((resolve) => socket.close(resolve));
const server = spawn("php", ["-S", `127.0.0.1:${port}`, fixture], {
  env: { ...process.env, LB_RATE_ROUTE_FIXTURE: "1", RATE_LIMIT_STORAGE_DIR: directory,
    TRUSTED_PROXIES: "127.0.0.1", JWT_SECRET: "synthetic-fixture-secret-for-rate-route-testing-123456789" },
  stdio: "ignore", windowsHide: true,
});
const base = `http://127.0.0.1:${port}`;
async function call(path, client, csrf) {
  return fetch(base + path, { method: "POST", headers: {
    "Content-Type": "application/json", "X-Forwarded-For": client,
    ...(csrf ? { "X-CSRF-Token": csrf } : {}),
  }, body: "{}" });
}
try {
  let token;
  for (let attempt = 0; attempt < 50; attempt++) {
    try { const response = await fetch(base + "/api/csrf-token"); token = (await response.json()).csrf_token; break; }
    catch { await new Promise((resolve) => setTimeout(resolve, 100)); }
  }
  assert.ok(token, "fixture must start and issue a CSRF token");
  const fixtureClient = await (await fetch(base + "/fixture/client", { headers: { "X-Forwarded-For": "192.0.2.11" } })).json();
  assert.equal(fixtureClient.resolved, "192.0.2.11", `Fixture proxy resolution failed: ${JSON.stringify(fixtureClient)}`);
  for (const [first, second, client] of [
    ["/api/newsletter/subscribe", "/api/contact", "192.0.2.11"],
    ["/api/contact", "/api/newsletter/subscribe", "192.0.2.12"],
  ]) {
    // Reset only our fixture's two exact buckets, keeping both directions independent.
    for (const key of ["contact", "newsletter"]) {
      for (const ip of ["192.0.2.11", "192.0.2.12"]) {
        const name = createHash("sha256").update(`${key}:${ip}`).digest("hex") + ".json";
        try { await unlink(join(directory, name)); } catch (error) { if (error.code !== "ENOENT") throw error; }
      }
    }
    assert.equal((await call(first, client)).status, 403, "CSRF rejection must precede rate limiting");
    const testBucket = createHash("sha256").update(`${first === "/api/contact" ? "contact" : "newsletter"}:${client}`).digest("hex") + ".json";
    try { assert.equal(JSON.parse(await readFile(join(directory, testBucket), "utf8")).length, 0, "CSRF failure must not consume budget"); }
    catch (error) { if (error.code !== "ENOENT") throw error; }
    for (let i = 0; i < 3; i++) assert.equal((await call(first, client, token)).status, 422, `${first} ${client} attempt ${i + 1}; fixture files: ${(await readdir(directory)).join(", ")}`);
    const limited = await call(first, client, token);
    assert.equal(limited.status, 429);
    assert.ok(Number(limited.headers.get("retry-after")) > 0);
    assert.equal((await call(second, client, token)).status, 422, "the other route keeps its own budget");
    for (let i = 0; i < 2; i++) assert.equal((await call(second, client, token)).status, 422);
    assert.equal((await call(second, client, token)).status, 429);
  }
  console.log("Contact and newsletter routes have independent limits, CSRF and Retry-After.");
} finally {
  if (server.exitCode === null && server.signalCode === null) {
    const exited = new Promise((resolve) => server.once("exit", resolve));
    server.kill();
    await exited;
  }
  for (const name of await readdir(directory)) {
    if (!/^(?:[a-f0-9]{64}\.json|app-error\.log(?:\.1)?|app-error\.lock)$/.test(name)) throw new Error("Unexpected fixture file; refusing cleanup.");
    await unlink(join(directory, name));
  }
  await rmdir(directory);
}
