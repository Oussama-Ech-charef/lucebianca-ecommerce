import assert from "node:assert/strict";
import { createServer } from "node:http";
import { chromium } from "playwright-core";

const listen = (server) => new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
const storefront = createServer((_request, response) => { response.writeHead(200, { "Content-Type": "text/html" }); response.end("<!doctype html><title>Cookie fixture</title>"); });
let storefrontOrigin;
const api = createServer((request, response) => {
  response.setHeader("Access-Control-Allow-Origin", storefrontOrigin);
  response.setHeader("Access-Control-Allow-Credentials", "true");
  response.setHeader("Content-Type", "application/json");
  if (request.url === "/set") response.setHeader("Set-Cookie", "lb_fixture=synthetic; HttpOnly; SameSite=Lax; Path=/");
  response.end(JSON.stringify({ sent: (request.headers.cookie ?? "").includes("lb_fixture=synthetic") }));
});
await listen(storefront);
await listen(api);
storefrontOrigin = `http://localhost:${storefront.address().port}`;
const apiOrigin = `http://localhost:${api.address().port}`;
const executablePath = process.env.LB_BROWSER_EXECUTABLE ?? "C:/Program Files/Google/Chrome/Application/chrome.exe";
let browser;
try {
  browser = await chromium.launch({ executablePath, headless: true });
  const page = await browser.newPage();
  await page.goto(storefrontOrigin);
  const result = await page.evaluate(async (origin) => {
    await fetch(`${origin}/set`, { credentials: "include" });
    return (await fetch(`${origin}/check`, { credentials: "include" })).json();
  }, apiOrigin);
  assert.equal(result.sent, true, "A SameSite=Lax cookie should accompany same-site cross-origin fetches.");
  console.log("Same-site localhost refresh-cookie transport passed in Chromium.");
} finally {
  if (browser) await browser.close();
  await new Promise((resolve) => api.close(resolve));
  await new Promise((resolve) => storefront.close(resolve));
}
