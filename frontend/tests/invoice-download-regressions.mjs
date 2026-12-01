import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/lib/invoice-download.ts", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2020 },
}).outputText;
let session = { token: "expired", user: { id: 1 } };
let epoch = 1;
let preflights = 0;
let preflightFailure = false;
let captured;
let fetchImpl = async (_url, options) => { captured = options; return { ok: true, blob: async () => "synthetic-pdf" }; };
const dependencies = {
  "@/lib/config": { API_URL: "https://fixture.test" },
  "@/lib/customer-request": { customerRequest: async () => {
    preflights++;
    if (preflightFailure) throw new Error("session expired");
    session = { token: "renewed", user: { id: 1 } };
  } },
  "@/lib/customer-session": { getLatestCustomerSession: () => session, customerSessionEpoch: () => epoch },
};
const module = { exports: {} };
vm.runInNewContext(compiled, {
  module, exports: module.exports, AbortController, setTimeout, clearTimeout,
  fetch: (...args) => fetchImpl(...args),
  require(name) { if (!(name in dependencies)) throw new Error(`Unexpected dependency: ${name}`); return dependencies[name]; },
});
const { fetchInvoiceBlob } = module.exports;
assert.equal(await fetchInvoiceBlob(42), "synthetic-pdf");
assert.equal(preflights, 1);
assert.equal(captured.headers.Authorization, "Bearer renewed");

let releaseBody;
fetchImpl = async () => ({ ok: true, blob: () => new Promise((resolve) => { releaseBody = resolve; }) });
const pending = fetchInvoiceBlob(42);
for (let i = 0; i < 20 && !releaseBody; i++) await new Promise((resolve) => setTimeout(resolve, 1));
assert.equal(typeof releaseBody, "function", "invoice body should be in flight before switching identity");
session = { token: "other", user: { id: 2 } };
epoch++;
releaseBody("private-pdf");
await assert.rejects(pending, /account session changed/);

preflightFailure = true;
let pdfRequests = 0;
fetchImpl = async () => { pdfRequests++; return { ok: true, blob: async () => "unexpected" }; };
await assert.rejects(fetchInvoiceBlob(42), /session expired/);
assert.equal(pdfRequests, 0);
preflightFailure = false;

fetchImpl = async (url, options) => { captured = { url, ...options }; return { ok: true, blob: async () => "guest-pdf" }; };
const beforeGuest = preflights;
assert.equal(await fetchInvoiceBlob(7, "guest / token"), "guest-pdf");
assert.equal(preflights, beforeGuest);
assert.match(captured.url, /token=guest%20%2F%20token/);
assert.equal(captured.headers.Authorization, undefined);
fetchImpl = async () => ({ ok: false, status: 404 });
await assert.rejects(fetchInvoiceBlob(7, "guest"), /Invoice not found/);
console.log("Invoice preflight renewal, identity changes, guest access and 404 privacy passed.");
