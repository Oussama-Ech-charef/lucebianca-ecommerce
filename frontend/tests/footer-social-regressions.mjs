import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/components/footer.tsx", import.meta.url), "utf8");
const configSource = readFileSync(new URL("../src/lib/config.ts", import.meta.url), "utf8");
const configModule = { exports: {} };
vm.runInNewContext(ts.transpileModule(configSource, { compilerOptions: { module: ts.ModuleKind.CommonJS } }).outputText,
  { module: configModule, exports: configModule.exports, process: { env: {} }, URL, console });
const compiled = ts.transpileModule(source, {
  compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, target: ts.ScriptTarget.ES2020 },
}).outputText;
const element = (type, props) => ({ type, props });
function render(links, validate = configModule.exports.isProductionSite) {
  const dependencies = {
    "react/jsx-runtime": { jsx: element, jsxs: element, Fragment: "fragment" },
    "next/image": { default: () => null }, "next/link": { default: () => null },
    "@/components/newsletter-form": { default: () => null },
    "@/lib/config": { SOCIAL_LINKS: links, isProductionSite: validate },
  };
  const module = { exports: {} };
  vm.runInNewContext(compiled, { module, exports: module.exports,
    require(name) { if (!(name in dependencies)) throw new Error(`Unexpected dependency: ${name}`); return dependencies[name]; } });
  return module.exports.default();
}
function anchors(node) {
  if (Array.isArray(node)) return node.flatMap(anchors);
  if (!node || typeof node !== "object") return [];
  return [...(node.type === "a" ? [node.props] : []), ...anchors(node.props?.children)];
}
assert.equal(anchors(render({ instagram: "#", facebook: "#", x: "#" })).length, 0);
assert.equal(anchors(render(configModule.exports.SOCIAL_LINKS)).length, 0, "Current unconfigured accounts must not produce links.");
const configured = anchors(render({ instagram: "https://example.test/confirmed", facebook: "#", x: "" }));
assert.equal(configured.length, 1);
assert.equal(configured[0]["aria-label"], "Instagram");
assert.equal(configured[0].href, "https://example.test/confirmed");
assert.equal(configured[0].rel, "noopener noreferrer");
console.log("Footer omits placeholder socials and preserves configured-link semantics.");
