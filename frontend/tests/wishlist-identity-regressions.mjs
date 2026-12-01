import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/lib/wishlist.ts", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2020 },
}).outputText;
class ApiError extends Error {
  constructor(status, message, payload) { super(message); this.status = status; this.payload = payload; }
}
let session = { token: "token-a", user: { id: 1 } };
let epoch = 1;
let resolveCsrf;
let mutations = 0;
const dependencies = {
  "@/lib/api": { ApiError, fetchCsrfToken: () => new Promise((resolve) => { resolveCsrf = resolve; }) },
  "@/lib/customer-session": { getLatestCustomerSession: () => session, customerSessionEpoch: () => epoch },
  "@/lib/customer-request": { customerRequest: async () => { mutations++; return { data: { added: true } }; } },
};
const module = { exports: {} };
vm.runInNewContext(compiled, {
  module, exports: module.exports,
  require(name) { if (!(name in dependencies)) throw new Error(`Unexpected dependency: ${name}`); return dependencies[name]; },
});
const { addToWishlist, removeFromWishlist, fetchWishlist } = module.exports;

const pendingAdd = addToWishlist(42, "token-a");
session = { token: "token-b", user: { id: 2 } };
epoch++;
resolveCsrf("synthetic");
await assert.rejects(pendingAdd, (error) => error.status === 409 && error.payload.code === "session_changed");
assert.equal(mutations, 0, "An old action must not mutate the new account");
await assert.rejects(fetchWishlist("token-a"), (error) => error.status === 409);
assert.equal(mutations, 0);

const pendingRemove = removeFromWishlist(42, "token-b");
session = null;
epoch++;
resolveCsrf("synthetic");
await assert.rejects(pendingRemove, (error) => error.status === 409);
assert.equal(mutations, 0, "Logout must cancel a pre-CSRF mutation");

session = { token: "token-c", user: { id: 3 } };
epoch++;
const sameOwner = addToWishlist(42, "token-c");
session = { token: "refreshed-token-c", user: { id: 3 } };
resolveCsrf("synthetic");
assert.equal((await sameOwner).added, true);
assert.equal(mutations, 1, "Token renewal for the same identity remains supported");
console.log("Wishlist actions remain bound to their initiating customer identity.");
