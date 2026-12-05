import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

function load(path, deps = {}, globals = {}) {
  const source = readFileSync(new URL(path, import.meta.url), "utf8");
  const code = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX } }).outputText;
  const testModule = { exports: {} };
  vm.runInNewContext(code, { module: testModule, exports: testModule.exports, ...globals,
    require(name) { if (!(name in deps)) throw new Error(`Unexpected dependency: ${name}`); return deps[name]; } });
  return testModule.exports;
}
const { runBulkDelete } = load("../src/lib/bulk-delete.ts", {}, { AbortController, setTimeout, clearTimeout });
const items = [{ id: 1, label: "one" }, { id: 2, label: "two" }, { id: 3, label: "three" }];
const calls = [];
const mixed = await runBulkDelete(items, async (id) => {
  calls.push(id); return id === 1 ? { ok: true, status: 204 } : id === 2 ? { ok: false, status: 409 } : { ok: false, status: 404 };
}, () => true);
assert.deepEqual(calls, [1, 2, 3]);
assert.equal(mixed.deleted[0].id, 1);
assert.equal(mixed.blocked[0].id, 2);
assert.equal(mixed.missing[0].id, 3);
let count = 0;
const failed = await runBulkDelete(items, async () => { count++; throw new Error("offline"); }, () => true);
assert.equal(count, 1);
assert.equal(failed.pending.length, 3, "An ambiguous request must stop the batch.");
let timeoutSignal;
const timedOut = await runBulkDelete(items, (_id, signal) => { timeoutSignal = signal; return new Promise(() => {}); }, () => true, 10);
assert.equal(timedOut.pending.length, 3);
assert.equal(timeoutSignal.aborted, true, "A stalled request must be aborted and the batch stopped.");
const forbidden = await runBulkDelete(items, async () => ({ status: 401, ok: false }), () => true);
assert.equal(forbidden.pending.length, 3);
count = 0;
const changed = await runBulkDelete(items, async () => { count++; return { status: 204, ok: true }; }, () => count === 0);
assert.equal(changed.deleted.length, 1);
assert.equal(changed.pending.length, 2, "A changed session must stop remaining requests.");

let stateCursor = 0, refCursor = 0;
const states = [], refs = [];
const element = (type, props) => ({ type, props });
let confirmation = "", selectedRequest = [], finished;
let confirmResult = true, sessionToken = "fixture", releaseConfirmation;
const react = {
  useState(initial) { const index = stateCursor++; if (!(index in states)) states[index] = initial;
    return [states[index], (value) => { states[index] = typeof value === "function" ? value(states[index]) : value; }]; },
  useRef(initial) { const index = refCursor++; return refs[index] ??= { current: initial }; },
  useEffect(fn) { fn(); },
};
const dependencies = {
  react, "react/jsx-runtime": { jsx: element, jsxs: element, Fragment: "fragment" },
  "@/components/action-dialog": { useActionDialog: () => ({ confirmAction: async (message) => { confirmation = message; return confirmResult === "wait" ? new Promise((resolve) => { releaseConfirmation = resolve; }) : confirmResult; } }) },
  "@/components/toast": { useToast: () => ({ show() {}, success() {}, error() {}, info() {} }) },
  "@/lib/admin": { getAdminSession: () => ({ token: sessionToken }),
    adminRequest: async (path) => { selectedRequest.push(path); return { ok: true, status: 204 }; } },
  "@/lib/bulk-delete": { runBulkDelete },
};
const component = load("../src/components/bulk-delete.tsx", dependencies);
const props = { items, label: "products", path: "/api/admin/products", onFinished: (ids) => { finished = Array.from(ids); } };
function render() { stateCursor = 0; refCursor = 0; return component.useBulkDelete(props); }
function flatten(node) { if (Array.isArray(node)) return node.flatMap(flatten); if (!node || typeof node !== "object") return []; return [node, ...flatten(node.props?.children)]; }
let bulk = render();
assert.equal(component.BulkCheckbox({ bulk, id: 1, label: "one" }).props.checked, false);
component.BulkSelectAll({ bulk }).props.children[0].props.onChange();
bulk = render();
assert.ok(items.every((item) => component.BulkCheckbox({ bulk, id: item.id, label: item.label }).props.checked), "Select all must select the shown items.");
component.BulkCheckbox({ bulk, id: 2, label: "two" }).props.onChange();
bulk = render();
const button = flatten(component.BulkToolbar({ bulk, mobileClass: "" })).find((node) => node.type === "button" && String(node.props.children).includes("Delete selected"));
assert.equal(button.props.children, "Delete selected (2)");
button.props.onClick();
for (let i = 0; i < 20 && !finished; i++) await new Promise((resolve) => setTimeout(resolve, 1));
assert.deepEqual(selectedRequest, ["/api/admin/products/1", "/api/admin/products/3"]);
assert.deepEqual(finished, [1, 3]);
assert.match(confirmation, /one/);
assert.match(confirmation, /three/);
assert.doesNotMatch(confirmation, /two/);
props.scope = "page-2";
bulk = render();
assert.equal(bulk.selected.length, 0, "Changing page must clear the selected IDs.");
bulk.toggle(1);
bulk = render();
confirmResult = false;
selectedRequest = [];
await bulk.removeSelected();
assert.equal(selectedRequest.length, 0, "Cancelling confirmation must not send a deletion.");
confirmResult = "wait";
bulk = render();
const pendingConfirmation = bulk.removeSelected();
sessionToken = "other-session";
releaseConfirmation(true);
await pendingConfirmation;
assert.equal(selectedRequest.length, 0, "A session change during confirmation must not send a deletion.");
assert.match(render().summary, /session or list changed/);
console.log("Bulk selection, confirmation, partial failures and session safety passed.");
