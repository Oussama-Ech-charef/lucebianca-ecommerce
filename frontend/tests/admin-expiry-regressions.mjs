import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/lib/admin.ts", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS } }).outputText;
const testModule = { exports: {} };
const dependencies = { "@/lib/api": {}, "./config": { ADMIN_COOKIE_NAME: "test", API_URL: "http://localhost" } };
const storage = new Map();
const window = { location: { protocol: "https:" }, localStorage: {
  setItem(key, value) { storage.set(key, value); },
  getItem(key) { return storage.get(key) ?? null; },
  removeItem(key) { storage.delete(key); },
} };
const document = { cookie: "" };
let releaseCsrf;
let deletesSent = 0;
dependencies["@/lib/api"].fetchCsrfToken = () => new Promise((resolve) => { releaseCsrf = resolve; });
vm.runInNewContext(compiled, { module: testModule, exports: testModule.exports, atob: (input) => Buffer.from(input, "base64").toString("binary"),
  window, document,
  fetch: async () => { deletesSent++; return { ok: true }; },
  require(name) { if (!(name in dependencies)) throw new Error(`Unexpected dependency: ${name}`); return dependencies[name]; } });
const token = (payload) => `header.${Buffer.from(JSON.stringify(payload)).toString("base64url")}.signature`;
assert.equal(testModule.exports.adminTokenExpiry(token({ exp: 1800000000 })), 1800000000000);
for (const invalid of ["", "bad.token", token({}), token({ exp: "1800000000" }), token({ exp: -1 })]) {
  assert.equal(testModule.exports.adminTokenExpiry(invalid), null);
}
const credential = token({ exp: 1800000000 });
testModule.exports.saveAdminSession({ token: credential, admin: { id: 1 } });
assert.equal(testModule.exports.getAdminSession().token, credential);
assert.equal(document.cookie, "test=1; path=/; SameSite=Lax; Secure");
assert.ok(!document.cookie.includes(credential), "Gate cookie must not contain the access token.");
document.cookie = `other=value; test=${credential}`;
assert.equal(testModule.exports.getAdminSession().token, credential);
assert.equal(document.cookie, "test=1; path=/; SameSite=Lax; Secure", "Legacy gate tokens are replaced when the session is read.");
testModule.exports.clearAdminSession();
assert.equal(testModule.exports.getAdminSession(), null);
assert.match(document.cookie, /Max-Age=0/);
let allowed = true;
const delayed = testModule.exports.adminRequest("/api/admin/products/1", { token: "fixture" }, { method: "DELETE", beforeSend: () => allowed });
allowed = false;
releaseCsrf("fixture");
await assert.rejects(delayed, /cancelled before it was sent/);
assert.equal(deletesSent, 0, "A changed session must stop the request after CSRF acquisition.");
const abort = new AbortController();
const aborted = testModule.exports.adminRequest("/api/admin/products/1", { token: "fixture" }, { method: "DELETE", signal: abort.signal });
abort.abort(); releaseCsrf("fixture");
await assert.rejects(aborted, /cancelled before it was sent/);
assert.equal(deletesSent, 0, "An aborted request must not send after CSRF acquisition.");
console.log("Admin JWT expiry is decoded for sign-in redirect and invalid expiry is rejected.");
