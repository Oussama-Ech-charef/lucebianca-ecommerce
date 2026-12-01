import assert from "node:assert/strict";
import { chromium } from "playwright-core";

const base = process.env.LB_BROWSER_BASE_URL ?? "http://127.0.0.1:3010";
if (!["127.0.0.1", "localhost"].includes(new URL(base).hostname)) throw new Error("Loopback server required");
const executablePath = process.env.LB_BROWSER_EXECUTABLE ?? "C:/Program Files/Google/Chrome/Application/chrome.exe";
const browser = await chromium.launch({ executablePath, headless: true });
try {
  const context = await browser.newContext();
  const token = `header.${Buffer.from(
    JSON.stringify({ exp: Math.floor(Date.now() / 1000) + 3600 }),
  ).toString("base64url")}.synthetic`;
  await context.addInitScript(({ token }) => {
    localStorage.setItem("lucebianca:admin:session:v1", JSON.stringify({ token, admin: {
      id: 1, name: "Test Admin", email: "admin@example.test", role: "admin", created_at: "2026-01-01",
    } }));
  }, { token });
  await context.addCookies([{ name: "lb_admin_session", value: token, url: base }]);
  let retry = false;
  let retryCategoryProducts = false;
  await context.route("**/*", async (route) => {
    const url = new URL(route.request().url());
    if (!url.pathname.startsWith("/api/")) {
      return url.origin === base ? route.continue() : route.fulfill({ status: 204, body: "" });
    }
    const send = (body, status = 200) => route.fulfill({ status, contentType: "application/json",
      headers: { "Access-Control-Allow-Origin": base, "Access-Control-Allow-Credentials": "true",
        "Access-Control-Allow-Headers": "Content-Type, Authorization", "Access-Control-Allow-Methods": "GET, OPTIONS" },
      body: JSON.stringify(body) });
    if (route.request().method() === "OPTIONS") return send({});
    if (url.pathname === "/api/admin/auth/me") return send({ data: { id: 1, name: "Test Admin", email: "admin@example.test", role: "admin" } });
    if (url.pathname === "/api/admin/categories") return send({ data: [{ id: 1, name: "Tops", slug: "tops", created_at: "2026-01-01" }] });
    if (url.pathname === "/api/admin/sizes" || url.pathname === "/api/admin/colors") return send({ data: [] });
    if (url.pathname === "/api/categories") return send({ data: [{ id: 1, name: "Tops", slug: "tops" }] });
    if (url.pathname === "/api/products") return retryCategoryProducts ? send({ data: [{ name: "Test product", slug: "test-product" }] }) : send({ error: "Unavailable" }, 503);
    if (url.pathname === "/api/sizes") return retry ? send({ data: [{ name: "M" }] }) : send({ error: "Unavailable" }, 503);
    if (url.pathname === "/api/colors") return retry ? send({ data: [{ name: "Blue" }] }) : send({ data: [null] });
    return send({ error: "Unexpected fixture request" }, 404);
  });
  const page = await context.newPage();
  await page.goto(`${base}/admin/products/new`, { waitUntil: "domcontentloaded" });
  const alert = page.getByRole("alert").filter({ hasText: "Could not load sizes, colors" });
  await alert.waitFor();
  assert.equal(await page.locator("#category_id option", { hasText: "Tops" }).count(), 1);
  await page.locator("#name").fill("Unsaved product");
  retry = true;
  await page.getByRole("button", { name: "Retry loading options" }).click();
  await alert.waitFor({ state: "detached" });
  assert.equal(await page.locator("#name").inputValue(), "Unsaved product");
  assert.equal(await page.locator("#category_id option", { hasText: "Tops" }).count(), 1);
  await page.goto(`${base}/admin/categories`, { waitUntil: "domcontentloaded" });
  await page.getByRole("button", { name: "View", exact: true }).first().click();
  const categoryAlert = page.getByRole("alert").filter({ hasText: "Could not load products in this category" });
  await categoryAlert.waitFor();
  retryCategoryProducts = true;
  await page.getByRole("button", { name: "Retry loading products" }).click();
  await page.getByRole("link", { name: "Test product" }).waitFor();
  assert.equal(await categoryAlert.count(), 0);
  await context.close();
  console.log("Admin option and category product requests recover after errors without losing form input.");
} finally {
  await browser.close();
}
