import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/app/admin/(protected)/products/products-client.tsx", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX } }).outputText;
const element = (type, props) => ({ type, props });
const product = { id: 1, name: "Fixture", slug: "fixture", base_price: "10", sale_price: null, is_active: 1, category_id: null };
const BulkCheckboxStub = () => null;

function createFixture(request) {
  const states = [];
  const refs = [];
  let stateIndex = 0, refIndex = 0, redirected = null, cleared = false;
  const deps = {
    react: {
      useState(initial) { const i = stateIndex++; if (!(i in states)) states[i] = i === 0 ? [product] : i === 1 ? false : initial;
        return [states[i], (next) => { states[i] = typeof next === "function" ? next(states[i]) : next; }]; },
      useRef(initial) { const i = refIndex++; return refs[i] ??= { current: initial }; },
      useEffect() {}, useCallback(fn) { return fn; },
    },
    "react/jsx-runtime": { jsx: element, jsxs: element, Fragment: "fragment" },
    "next/link": { default: "link" }, "next/navigation": { useRouter: () => ({ replace: (path) => { redirected = path; } }) },
    "@/lib/admin": { adminRequest: request, getAdminSession: () => ({ token: "fixture" }), clearAdminSession: () => { cleared = true; } },
    "@/components/action-dialog": { useActionDialog: () => ({ confirmAction: async () => true }) },
    "@/components/bulk-delete": { useBulkDelete: () => ({}), BulkToolbar: () => null, BulkCheckbox: BulkCheckboxStub, BulkSelectAll: () => null },
    "@/components/toast": { useToast: () => ({ show() {}, success() {}, error() {}, info() {} }) },
    "@/lib/use-modal-dialog": { useModalDialog() {} }, "@/lib/config": { API_URL: "http://fixture.test" },
  };
  const testModule = { exports: {} };
  vm.runInNewContext(compiled, { module: testModule, exports: testModule.exports, confirm: () => true,
    require(name) { if (!(name in deps)) throw new Error(`Unexpected dependency: ${name}`); return deps[name]; } });
  function render() { stateIndex = 0; refIndex = 0; return testModule.exports.default(); }
  return { render, get redirected() { return redirected; }, get cleared() { return cleared; } };
}
function nodes(node) {
  if (Array.isArray(node)) return node.flatMap(nodes);
  if (!node || typeof node !== "object") return [];
  return [node, ...nodes(node.props?.children)];
}
function findDelete(tree) { return nodes(tree).find((node) => node.type === "button" && node.props?.children === "Delete"); }
function alertText(tree) { return nodes(tree).find((node) => node.props?.role === "alert")?.props.children[0].props.children; }
const rowFixture = createFixture(async () => ({ status: 204, ok: true }));
const productRow = nodes(rowFixture.render()).find((node) => node.type === "tr" && nodes(node).some((child) => child.type === BulkCheckboxStub));
const rowCells = productRow.props.children;
assert.equal(rowCells.at(-1).type, "td");
assert.ok(nodes(rowCells.at(-1)).some((child) => child.type === BulkCheckboxStub), "Selection checkbox belongs inside the end of the product row.");
for (const [status, expected] of [[409, /ordered.*Deactivate/], [403, /authorize/], [404, /no longer exists/], [500, /confirm whether/]]) {
  const fixture = createFixture(async () => ({ status, ok: false }));
  await findDelete(fixture.render()).props.onClick();
  assert.match(alertText(fixture.render()), expected);
}
const failed = createFixture(async () => { throw new Error("offline"); });
await findDelete(failed.render()).props.onClick();
assert.match(alertText(failed.render()), /reach the server/);
const expired = createFixture(async () => ({ status: 401, ok: false }));
await findDelete(expired.render()).props.onClick();
assert.equal(expired.redirected, "/admin/login");
assert.equal(expired.cleared, true);
let calls = 0, release;
const pending = createFixture(() => { calls++; return new Promise((resolve) => { release = resolve; }); });
const button = findDelete(pending.render());
const first = button.props.onClick();
await button.props.onClick();
assert.equal(calls, 1, "Concurrent clicks must not send duplicate deletes.");
release({ status: 204, ok: true });
await first;
assert.equal(alertText(pending.render()), undefined);
console.log("Product deletion reports failures, handles sessions and prevents duplicate submissions.");
