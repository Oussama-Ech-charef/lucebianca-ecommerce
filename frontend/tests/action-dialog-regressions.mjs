import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/components/action-dialog.tsx", import.meta.url), "utf8");
const code = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX } }).outputText;
let state, cursor = 0, refs = [], modal;
const element = (type, props) => ({ type, props });
const context = { Provider: "provider" };
const dependencies = {
  react: { createContext: () => context, useContext: () => null, useCallback: (fn) => fn, useEffect() {},
    useState(initial) { if (state === undefined) state = initial; return [state, (next) => { state = next; }]; },
    useRef(initial) { const index = cursor++; return refs[index] ??= { current: initial }; } },
  "react/jsx-runtime": { jsx: element, jsxs: element, Fragment: "fragment" },
  "react-dom": { createPortal: (node) => node },
  "next/navigation": { usePathname: () => "/admin/orders" },
  "@/lib/use-modal-dialog": { useModalDialog: (options) => { modal = options; } },
};
const testModule = { exports: {} };
vm.runInNewContext(code, { module: testModule, exports: testModule.exports, document: { body: {} },
  require(name) { if (!(name in dependencies)) throw new Error(`Unexpected dependency: ${name}`); return dependencies[name]; } });
function render() { cursor = 0; return testModule.exports.ActionDialogProvider({ children: "page" }); }
function descendants(node) {
  if (Array.isArray(node)) return node.flatMap(descendants);
  if (!node || typeof node !== "object") return [];
  return [node, ...descendants(node.props?.children)];
}
let tree = render();
const action = tree.props.value;
const cancelled = action.confirmAction("Delete fixture?");
assert.equal(await action.confirmAction("Another action?"), false, "A second action must not replace a pending dialog.");
tree = render();
const panel = descendants(tree).find((node) => node.props?.role === "dialog");
assert.equal(panel.props["aria-modal"], "true");
assert.equal(modal.open, true);
assert.ok(modal.initialFocusRef, "Cancel is the initial focus target.");
descendants(panel).find((node) => node.type === "button" && node.props.children === "Cancel").props.onClick();
assert.equal(await cancelled, false);
assert.equal(render().props.children[1], null);

const confirmed = action.confirmAction("Cancel order?");
tree = render();
descendants(tree).find((node) => node.type === "button" && node.props.children === "Confirm").props.onClick();
assert.equal(await confirmed, true);

const escaped = action.confirmAction("Delete message?");
render(); modal.onClose();
assert.equal(await escaped, false);

const notice = action.showNotice("Could not save category.");
tree = render();
assert.ok(descendants(tree).some((node) => node.props?.children === "Could not save category."));
descendants(tree).find((node) => node.type === "button" && node.props.children === "OK").props.onClick();
await notice;
console.log("Action dialog confirmation, cancel, Escape, notice and concurrent-request handling passed.");
