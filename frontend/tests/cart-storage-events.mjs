import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { createServer } from "node:http";
import { chromium } from "playwright-core";
import ts from "typescript";

const source = readFileSync(new URL("../src/lib/cart-context.tsx", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, {
  compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, target: ts.ScriptTarget.ES2020 },
}).outputText + "\nexports.__test = { subscribe, getSnapshot, latestSnapshot, commit, withCartMutation };";
const server = createServer((_request, response) => { response.writeHead(200, { "Content-Type": "text/html" }); response.end("<!doctype html><title>Cart storage fixture</title>"); });
await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
const address = server.address();
const executablePath = process.env.LB_BROWSER_EXECUTABLE ?? "C:/Program Files/Google/Chrome/Application/chrome.exe";
let browser;
const within = (label, promise, milliseconds = 5000) => Promise.race([
  promise,
  new Promise((_, reject) => setTimeout(() => reject(new Error(`Timed out during ${label} after ${milliseconds}ms`)), milliseconds)),
]);
try {
  console.log("cart test: launching Chromium");
  browser = await within("Chromium launch", chromium.launch({ executablePath, headless: true }));
  const context = await browser.newContext();
  const first = await context.newPage();
  const second = await context.newPage();
  const url = `http://127.0.0.1:${address.port}/`;
  await within("first page navigation", first.goto(url));
  await within("second page navigation", second.goto(url));
  assert.equal(await first.evaluate(() => "locks" in navigator && typeof navigator.locks?.request === "function"), true, "Web Locks API must be available for cross-tab atomicity");
  console.log("cart test: Web Locks available");
  await first.evaluate((code) => {
    const module = { exports: {} };
    const require = (name) => {
      if (name === "react") return { createContext: () => ({}) };
      if (name === "react/jsx-runtime") return {};
      throw new Error(`Unexpected dependency ${name}`);
    };
    new Function("module", "exports", "require", code)(module, module.exports, require);
    window.cartFixture = module.exports.__test;
    window.cartChanges = 0;
    window.cartUnsubscribe = window.cartFixture.subscribe(() => { window.cartChanges++; });
    window.cartFixture.getSnapshot();
  }, compiled);
  await second.evaluate((code) => {
    const module = { exports: {} };
    const require = (name) => {
      if (name === "react") return { createContext: () => ({}) };
      if (name === "react/jsx-runtime") return {};
      throw new Error(`Unexpected dependency ${name}`);
    };
    new Function("module", "exports", "require", code)(module, module.exports, require);
    window.cartFixture = module.exports.__test;
  }, compiled);
  const key = "lucebianca:cart:v1";
  const item = { variant_id: 1, product_id: 1, product_slug: "fixture", product_name: "Fixture", quantity: 1, unit_price: 20, stock_quantity: 10 };
  await second.evaluate(({ key, item }) => localStorage.setItem(key, JSON.stringify({ items: [item], completed_order_ids: [] })), { key, item });
  await first.waitForFunction(() => window.cartFixture.getSnapshot().length === 1);
  await second.evaluate((key) => {
    const value = JSON.parse(localStorage.getItem(key));
    value.items[0].quantity = 3;
    localStorage.setItem(key, JSON.stringify(value));
  }, key);
  await first.waitForFunction(() => window.cartFixture.getSnapshot()[0]?.quantity === 3);
  await second.evaluate((key) => localStorage.setItem(key, "invalid json"), key);
  await first.waitForTimeout(100);
  assert.equal(await first.evaluate(() => window.cartFixture.getSnapshot()[0]?.quantity), 3);
  await second.evaluate((key) => localStorage.removeItem(key), key);
  await first.waitForFunction(() => window.cartFixture.getSnapshot().length === 0);
  const changes = await first.evaluate(() => { window.cartUnsubscribe(); return window.cartChanges; });
  assert.equal(changes, 3);
  await second.evaluate(({ key, item }) => localStorage.setItem(key, JSON.stringify([item])), { key, item });
  await first.waitForTimeout(100);
  assert.equal(await first.evaluate(() => window.cartChanges), changes);

  // Hold the first tab inside the same lock used by every cart mutation. The
  // second tab must read the first write after it obtains that lock, rather
  // than overwriting it with a stale pre-lock snapshot.
  await first.evaluate(() => localStorage.setItem("lucebianca:cart:v1", JSON.stringify({ items: [], completed_order_ids: [] })));
  const firstMutation = first.evaluate(async () => {
    await window.cartFixture.withCartMutation(async () => {
      const current = window.cartFixture.latestSnapshot();
      window.cartLockEntered = true;
      await new Promise((resolve) => setTimeout(resolve, 150));
      window.cartFixture.commit([...current, { variant_id: 11, product_id: 1, product_slug: "first", product_name: "First", quantity: 1, unit_price: 10, stock_quantity: 10 }]);
      await new Promise((resolve) => setTimeout(resolve, 25));
    });
  });
  await within("first lock acquisition", first.waitForFunction(() => window.cartLockEntered === true));
  await within("second contended mutation", second.evaluate(async () => {
    await window.cartFixture.withCartMutation(() => {
      const current = window.cartFixture.latestSnapshot();
      window.cartFixture.commit([...current, { variant_id: 22, product_id: 2, product_slug: "second", product_name: "Second", quantity: 1, unit_price: 20, stock_quantity: 10 }]);
    });
  }));
  await within("first contended mutation", firstMutation);
  const concurrentIds = await first.evaluate(() => window.cartFixture.latestSnapshot().map((entry) => entry.variant_id).sort());
  assert.deepEqual(concurrentIds, [11, 22]);
  await context.close();
  console.log("Cross-tab cart storage events and serialized concurrent mutations passed.");
} finally {
  console.log("cart test: cleanup");
  if (browser) await within("browser cleanup", browser.close());
  server.closeAllConnections?.();
  await within("fixture server cleanup", new Promise((resolve) => server.close(resolve)));
}
