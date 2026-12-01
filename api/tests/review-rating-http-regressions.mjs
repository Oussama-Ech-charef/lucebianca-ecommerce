import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { createServer } from "node:net";
import { fileURLToPath } from "node:url";

const router = fileURLToPath(new URL("./review-rating-http-fixture.php", import.meta.url));
const socket = createServer();
await new Promise((resolve, reject) => { socket.once("error", reject); socket.listen(0, "127.0.0.1", resolve); });
const port = socket.address().port;
await new Promise((resolve) => socket.close(resolve));
const server = spawn("php", ["-S", `127.0.0.1:${port}`, router], {
  env: { ...process.env, LB_REVIEW_HTTP_FIXTURE: "1" }, stdio: "ignore", windowsHide: true,
});
const base = `http://127.0.0.1:${port}`;
try {
  let credentials;
  for (let i = 0; i < 50; i++) {
    try { credentials = await (await fetch(base + "/fixture/token")).json(); break; }
    catch { await new Promise((resolve) => setTimeout(resolve, 100)); }
  }
  assert.ok(credentials?.token && credentials?.csrf);
  async function submit(rating, token = credentials.token, csrf = credentials.csrf) {
    return fetch(base + "/fixture/reviews", { method: "POST", headers: {
      "Content-Type": "application/json", "X-CSRF-Token": csrf, ...(token ? { Authorization: `Bearer ${token}` } : {}),
    }, body: JSON.stringify({ rating, comment: "fixture" }) });
  }
  assert.equal((await submit(5, "")).status, 401);
  assert.equal((await submit(5, credentials.token, "invalid")).status, 403);
  for (const rating of [0, 6, 4.9, "4.9", true, [], {}, "01"]) {
    const response = await submit(rating);
    assert.equal(response.status, 422, `Invalid rating ${JSON.stringify(rating)} must be rejected.`);
    assert.ok((await response.json()).errors.rating);
  }
  for (const rating of [1, 5, "3"]) {
    const response = await submit(rating);
    assert.equal(response.status, 201);
    assert.equal((await response.json()).data.id, 100 + Number(rating), "The validated integer must reach persistence unchanged.");
  }
  console.log("Authenticated HTTP review submission rejects fractional ratings and accepts whole numbers.");
} finally {
  if (server.exitCode === null && server.signalCode === null) {
    const exited = new Promise((resolve) => server.once("exit", resolve)); server.kill(); await exited;
  }
}
