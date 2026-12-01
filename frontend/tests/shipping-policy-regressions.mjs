import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/app/shipping/page.tsx", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, {
  compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, target: ts.ScriptTarget.ES2020 },
}).outputText;
let settings;
let unavailable = false;
const element = (type, props) => ({ type, props });
const ratesSource = readFileSync(new URL("../src/lib/shipping-cities.ts", import.meta.url), "utf8");
const ratesModule = { exports: {} };
vm.runInNewContext(ts.transpileModule(ratesSource, { compilerOptions: { module: ts.ModuleKind.CommonJS } }).outputText,
  { module: ratesModule, exports: ratesModule.exports, TextEncoder });
const dependencies = {
  "react/jsx-runtime": { jsx: element, jsxs: element, Fragment: "fragment" },
  "next/link": { default: () => null },
  "@/lib/shipping-cities": ratesModule.exports,
  "@/lib/storefront": {
    fetchPublicSettings: async () => { if (unavailable) throw new Error("synthetic outage"); return { data: settings }; },
    formatPrice: (value) => `MAD ${value}`,
  },
};
const module = { exports: {} };
vm.runInNewContext(compiled, {
  module, exports: module.exports,
  require(name) { if (!(name in dependencies)) throw new Error(`Unexpected dependency: ${name}`); return dependencies[name]; },
});
function text(node) {
  if (typeof node === "string" || typeof node === "number") return String(node);
  if (Array.isArray(node)) return node.map(text).join("");
  if (node && typeof node === "object") return text(node.props?.children);
  return "";
}
settings = { shipping_cities: JSON.stringify([{ city: "Tanger", cost: "35.00" }, { city: "Rabat", cost: "45.00" }]), free_shipping_threshold: "500.00" };
let output = text(await module.exports.default());
assert.match(output, /Tanger.*MAD 35/);
assert.match(output, /Rabat.*MAD 45/);
assert.match(output, /MAD 500/);
assert.match(output, /subtotal reaches.*before discounts/);
assert.doesNotMatch(output, /International|200 MAD|business days/);
settings = { shipping_cities: JSON.stringify([{ city: "Tanger", cost: "12.00" }]), free_shipping_threshold: "0" };
output = text(await module.exports.default());
assert.match(output, /MAD 12/);
assert.match(output, /No free-shipping threshold/);
settings = { shipping_cities: "malformed", free_shipping_threshold: "-1" };
output = text(await module.exports.default());
assert.match(output, /rates are currently unavailable/);
assert.doesNotMatch(output, /MAD /);
unavailable = true;
output = text(await module.exports.default());
assert.match(output, /rates are currently unavailable/);
console.log("Shipping settings, disabled threshold and unavailable policy states passed.");
