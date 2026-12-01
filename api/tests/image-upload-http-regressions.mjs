import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { readFile } from "node:fs/promises";
import { createServer } from "node:net";
import { fileURLToPath } from "node:url";

const router = fileURLToPath(new URL("./image-upload-http-fixture.php", import.meta.url));
const picture = await readFile(new URL("../resources/invoice-logo.png", import.meta.url));
const socket = createServer();
await new Promise((resolve, reject) => { socket.once("error", reject); socket.listen(0, "127.0.0.1", resolve); });
const port = socket.address().port;
await new Promise((resolve) => socket.close(resolve));
const server = spawn("php", ["-S", `127.0.0.1:${port}`, router], {
  env: { ...process.env, LB_IMAGE_HTTP_FIXTURE: "1" }, stdio: "ignore", windowsHide: true,
});
const base = `http://127.0.0.1:${port}`;
async function upload(query = "") {
  const form = new FormData();
  form.append("images[]", new Blob([picture], { type: "image/png" }), "fixture.png");
  return fetch(base + "/fixture" + query, { method: "POST", body: form });
}
try {
  let ready = false;
  for (let i = 0; i < 50; i++) {
    try { await fetch(base + "/fixture"); ready = true; break; }
    catch { await new Promise((resolve) => setTimeout(resolve, 100)); }
  }
  assert.ok(ready, "Fixture must start.");
  for (const query of ["", "?sort_order%5B%5D=65536", "?sort_order%5B%5D=1.5", "?sort_order%5B%5D=-1"]) {
    const response = await upload(query);
    assert.equal(response.status, 422);
    assert.ok((await response.json()).errors["sort_order.0"]);
  }
  const valid = await upload("?sort_order%5B%5D=0");
  assert.equal(valid.status, 503);
  assert.equal((await valid.json()).provider_reached, true, "A valid explicit sort order reaches the intentionally disabled provider.");
  console.log("Multipart image sorting rejects invalid and overflow values before provider access.");
} finally {
  if (server.exitCode === null && server.signalCode === null) {
    const exited = new Promise((resolve) => server.once("exit", resolve));
    server.kill();
    await exited;
  }
}
