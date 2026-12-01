import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/lib/api.ts", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2020 } }).outputText;
const module = { exports: {} };
let mode = "never";
let requestOptions;
function waitForAbort(signal) {
  return new Promise((resolve, reject) => {
    if (signal.aborted) return reject(signal.reason);
    signal.addEventListener("abort", () => reject(signal.reason), { once: true });
  });
}
vm.runInNewContext(compiled, {
  module, exports: module.exports, AbortController, setTimeout, clearTimeout,
  require(name) {
    if (name === "./config") return { API_URL: "http://fixture.test" };
    throw new Error(`Unexpected dependency: ${name}`);
  },
  fetch: async (_url, options) => {
    requestOptions = options;
    if (mode === "never") return waitForAbort(options.signal);
    if (mode === "body") return { ok: true, json: () => waitForAbort(options.signal) };
    if (mode === "limited") return { ok: false, status: 429, headers: { get: () => "12" }, json: async () => ({ error: "Busy" }) };
    return { ok: true, json: async () => ({ data: "ok" }) };
  },
});
const { api, ApiError, ApiTimeoutError, retryAfterMilliseconds } = module.exports;
assert.equal(retryAfterMilliseconds("12", 0), 12_000);
assert.equal(retryAfterMilliseconds("Thu, 01 Jan 1970 00:00:10 GMT", 5000), 5000);
assert.equal(retryAfterMilliseconds("Thu, 01 Jan 1970 00:00:01 GMT", 5000), 0);
for (const invalid of [null, "", "-1", "invalid"]) assert.equal(retryAfterMilliseconds(invalid, 0), null);
assert.equal(retryAfterMilliseconds("9999999999", 0), 2_147_483_647);
await assert.rejects(api("/slow", { timeoutMs: 10 }), (error) => error instanceof ApiTimeoutError && !(error instanceof ApiError));
mode = "body";
await assert.rejects(api("/slow-body", { timeoutMs: 10 }), (error) => error instanceof ApiTimeoutError);
mode = "never";
const caller = new AbortController();
const pending = api("/cancel", { signal: caller.signal, timeoutMs: 500 });
caller.abort(new Error("caller cancelled"));
await assert.rejects(pending, /caller cancelled/);
assert.equal(requestOptions.signal.aborted, true);
mode = "ok";
assert.equal((await api("/ok", { timeoutMs: 100 })).data, "ok");
mode = "limited";
await assert.rejects(api("/limited"), (error) => error instanceof ApiError && error.status === 429 && error.retryAfterMs === 12_000);
await assert.rejects(api("/invalid", { timeoutMs: 0 }), /positive finite duration/);
console.log("API deadlines, body timeout, cancellation and successful requests passed.");
