import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { createRequire } from "node:module";
import vm from "node:vm";
import { chromium } from "playwright-core";
import React from "react";
import { renderToStaticMarkup } from "react-dom/server";
import ts from "typescript";

// Render the actual component with a synthetic loaded shipping-tab state;
// browser checks exercise native label activation and accessible names.
const require = createRequire(import.meta.url);
const source = readFileSync(new URL("../src/app/admin/(protected)/settings/settings-client.tsx", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, {
  compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX },
}).outputText;
const module = { exports: {} };
let stateIndex = 0;
const state = [{ free_shipping_threshold: "500" }, false, false, null, [], [{ city: "Test city", cost: "30" }], "shipping"];
const editorSource = readFileSync(new URL("../src/app/admin/(protected)/settings/city-rates-editor.tsx", import.meta.url), "utf8");
const editorModule = { exports: {} };
vm.runInNewContext(ts.transpileModule(editorSource, { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX } }).outputText,
  { module: editorModule, exports: editorModule.exports, require: (name) => require(name) });
const dependencies = {
  react: { useState: () => [state[stateIndex++], () => {}], useEffect: () => {} },
  "react/jsx-runtime": require("react/jsx-runtime"),
  "next/navigation": { useRouter: () => ({ replace() {} }) },
  "@/lib/admin": {},
  "./accounts-tab": { default: () => null },
  "./size-guide-editor": { default: () => null },
  "@/lib/size-guide": {},
  "./city-rates-editor": editorModule.exports,
  "@/lib/shipping-cities": {},
  "@/components/toast": { useToast: () => ({ show() {}, success() {}, error() {}, info() {} }) },
  "@/components/floating-field": {
    FloatingInput: ({ id, label, containerClassName: _c, labelClassName: _l, error: _e, ...rest }) =>
      React.createElement(
        "div",
        null,
        React.createElement("input", { id, ...rest }),
        React.createElement("label", { htmlFor: id }, label),
      ),
    FloatingTextarea: ({ id, label, containerClassName: _c, labelClassName: _l, error: _e, ...rest }) =>
      React.createElement(
        "div",
        null,
        React.createElement("textarea", { id, ...rest }),
        React.createElement("label", { htmlFor: id }, label),
      ),
  },
};
vm.runInNewContext(compiled, {
  module,
  exports: module.exports,
  require(name) {
    if (!(name in dependencies)) throw new Error(`Unexpected dependency: ${name}`);
    return dependencies[name];
  },
});
const markup = renderToStaticMarkup(React.createElement(module.exports.default));
const executablePath = process.env.LB_BROWSER_EXECUTABLE ?? "C:/Program Files/Google/Chrome/Application/chrome.exe";
const browser = await chromium.launch({ executablePath, headless: true });
try {
  const page = await browser.newPage();
  await page.setContent(markup);
  for (const [label, id] of [
    ["Free Shipping Threshold (MAD)", "admin-free-shipping-threshold"],
  ]) {
    assert.equal(await page.getByLabel(label, { exact: true }).count(), 1);
    await page.locator(`label[for="${id}"]`).click();
    assert.equal(await page.evaluate(() => document.activeElement?.id), id);
    assert.equal(await page.locator(`[id="${id}"]`).count(), 1);
  }
  for (const label of ["City", "Price (MAD)"]) {
    assert.equal(await page.getByLabel(label, { exact: true }).count(), 1);
    await page.getByText(label, { exact: true }).click();
    assert.equal(await page.getByLabel(label, { exact: true }).evaluate((node) => document.activeElement === node), true);
  }
  assert.equal(
    await page.getByLabel("Free Shipping Threshold (MAD)").getAttribute("aria-describedby"),
    "admin-free-shipping-threshold-hint",
  );
  assert.equal(await page.locator("#admin-free-shipping-threshold-hint").textContent(), "Orders at or above this merchandise subtotal get free shipping before discounts");
  console.log("Shipping settings labels and native focus behavior passed.");
} finally {
  await browser.close();
}
