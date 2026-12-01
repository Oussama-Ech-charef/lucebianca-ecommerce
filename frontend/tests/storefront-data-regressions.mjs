import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

function load(relativePath, dependencies) {
  const source = readFileSync(new URL(relativePath, import.meta.url), "utf8");
  const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX },
  }).outputText;
  const module = { exports: {} };
  vm.runInNewContext(compiled, {
    module,
    exports: module.exports,
    URLSearchParams,
    require(name) {
      if (!(name in dependencies)) throw new Error(`Unexpected dependency: ${name}`);
      return dependencies[name];
    },
  });
  return module.exports;
}

let requestedPath;
const storefront = load("../src/lib/storefront.ts", { "@/lib/api": {
  api: async (path) => { requestedPath = path; return { data: [], meta: { per_page: 6 } }; },
} });
assert.equal(storefront.buildProductQuery({}), "");
const query = new URLSearchParams(storefront.buildProductQuery({
  page: "2", per_page: "6", search: "  blue & white  ", category: "summer",
}));
assert.equal(query.get("page"), "2");
assert.equal(query.get("per_page"), "6");
assert.equal(query.get("search"), "blue & white");
assert.equal(query.get("category"), "summer");
assert.equal(new URLSearchParams(storefront.buildProductQuery({ per_page: "" })).has("per_page"), false);
await storefront.fetchProducts({ search: "blue & white", per_page: "6" });
const request = new URL(requestedPath, "http://fixture.test");
assert.equal(request.pathname, "/api/products");
assert.equal(request.searchParams.get("per_page"), "6");
assert.equal(request.searchParams.get("search"), "blue & white");

const pricing = load("../src/lib/pricing.ts", {});
assert.equal(pricing.effectiveSalePrice("100.00", "80.00"), "80.00");
for (const invalid of [null, undefined, "", "0", "100", "150", "NaN"]) {
  assert.equal(pricing.effectiveSalePrice("100.00", invalid), null);
}
const variants = [{ price: "120" }, { price: "90" }, { price: null }];
const saleRange = pricing.productPriceRange("100", "80", variants);
assert.equal(saleRange.low, 80);
assert.equal(saleRange.high, 80);
const regularRange = pricing.productPriceRange("100", null, variants);
assert.equal(regularRange.low, 90);
assert.equal(regularRange.high, 120);
assert.equal(pricing.productPriceRange("100", null, []).low, 100);

function deferred() {
  let resolve, reject;
  const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
  return { promise, resolve, reject };
}
function containsText(node, text) {
  if (node === text) return true;
  if (Array.isArray(node)) return node.some((child) => containsText(child, text));
  return Boolean(node && typeof node === "object" && containsText(node.props?.children, text));
}
async function checkIndependentFailure(failed) {
  const arrivals = deferred();
  const offers = deferred();
  const started = [];
  const createElement = (type, props) => ({ type, props });
  const page = load("../src/app/page.tsx", {
    "react/jsx-runtime": { jsx: createElement, jsxs: createElement, Fragment: "fragment" },
    "@/components/hero": { default: () => null },
    "next/link": { default: () => null },
    "./shop/product-card": { default: () => null },
    "@/lib/storefront": {
      fetchNewArrivals: () => { started.push("arrivals"); return arrivals.promise; },
      fetchSpecialOffers: () => { started.push("offers"); return offers.promise; },
    },
  });
  const rendering = page.default();
  assert.deepEqual(started, ["arrivals", "offers"]);
  const product = { id: 1 };
  if (failed === "offers") {
    arrivals.resolve({ data: [product] });
    offers.reject(new Error("synthetic failure"));
  } else {
    arrivals.reject(new Error("synthetic failure"));
    offers.resolve({ data: [product] });
  }
  const tree = await rendering;
  assert.equal(containsText(tree, "New Arrivals"), failed !== "arrivals");
  assert.equal(containsText(tree, "Special Offers"), failed !== "offers");
}
await checkIndependentFailure("arrivals");
await checkIndependentFailure("offers");
console.log("Storefront query serialization and independent concurrent homepage requests passed.");
