// Run against the isolated Next dev server; every API response is synthetic.
// No database, payment gateway, mailer, or production account is contacted.
import { chromium } from "playwright-core";
import { createServer } from "node:http";
import { existsSync } from "node:fs";

const base = process.env.LB_BROWSER_BASE_URL ?? "http://127.0.0.1:3010";
if (!["127.0.0.1", "localhost"].includes(new URL(base).hostname)) throw new Error("A loopback test server is required.");
const executablePath = process.env.LB_BROWSER_EXECUTABLE ?? "C:/Program Files/Google/Chrome/Application/chrome.exe";
if (!existsSync(executablePath)) throw new Error("An installed browser is required; this suite never downloads one.");
const cartStorage = "lucebianca:cart:v1";
const attemptStorage = "lucebianca:checkout:attempt:v1";
const fixtureItem = { variant_id: 101, product_id: 1, product_slug: "synthetic-tee", product_name: "Synthetic tee",
  image_url: null, size: "M", color: "White", sku: "SYNTHETIC-101", unit_price: 20, stock_quantity: 100, quantity: 1 };
const serverOrders = new Map();
let assertions = 0;
let cases = 0;
function check(condition, label) { assertions += 1; if (!condition) throw new Error(label); }
async function until(predicate, label) {
  const end = Date.now() + 15000;
  while (Date.now() < end) { if (await predicate()) return; await new Promise(resolve => setTimeout(resolve, 40)); }
  throw new Error(label);
}
function quoteFor(items, price, shipping = 10, coupon = null) {
  const subtotal = items.reduce((sum, item) => sum + price * item.quantity, 0);
  const discount = coupon === "SAVE10" ? Math.round(subtotal * 10) / 100 : 0;
  return { items: items.map(({ variant_id, quantity }) => ({ variant_id, quantity, unit_price: price.toFixed(2) })),
    subtotal_amount: subtotal.toFixed(2), discount_amount: discount.toFixed(2), shipping_cost: shipping.toFixed(2),
    total_amount: (subtotal - discount + shipping).toFixed(2), coupon_code: coupon };
}
function orderFor(payload) {
  return { id: 701, user_id: null, status: "pending", payment_status: "pending", payment_method: payload.payment_method,
    customer_name: payload.customer_name, phone: payload.phone, email: payload.email, shipping_address: payload.shipping_address,
    city: payload.city, postal_code: payload.postal_code, ...payload.expected_quote,
    coupon_id: null, created_at: "2026-10-24 12:00:00", lookup_token: "synthetic-order-token",
    items: payload.items.map((item, index) => ({ id: index + 1, product_variant_id: item.variant_id, quantity: item.quantity,
      price_at_purchase: payload.expected_quote.items.find(line => line.variant_id === item.variant_id).unit_price,
      product_name: "Synthetic tee", product_slug: "synthetic-tee", product_id: 1, size: "M", color: "White", sku: "SYNTHETIC", image_url: null })) };
}

// The valid historical confirmation is server-rendered. Only this read fixture
// is exposed to Next; all other server-side API paths fail closed.
const fixtureApi = createServer((request, response) => {
  const url = new URL(request.url, "http://127.0.0.1:9099");
  const match = /^\/api\/orders\/(\d+)$/.exec(url.pathname);
  const order = match ? serverOrders.get(Number(match[1])) : null;
  const allowed = request.method === "GET" && order && url.searchParams.get("token") === order.lookup_token;
  response.writeHead(allowed ? 200 : 404, { "Content-Type": "application/json" });
  response.end(JSON.stringify(allowed ? { data: order } : { error: "Synthetic resource not found." }));
});
await new Promise((resolve, reject) => { fixtureApi.once("error", reject); fixtureApi.listen(9099, "127.0.0.1", resolve); });
let browser;

async function scenario(name, action, options = {}) {
  const context = await browser.newContext({ viewport: { width: 1280, height: 960 } });
  const state = { price: 25, shipping: 10, cartCalls: 0, orders: [], unhandled: [], delayCart: 0, onOrder: null,
    whatsappNumber: options.whatsappNumber ?? "212612345678" };
  await context.addInitScript(({ item, signedIn }) => {
    window.syntheticWhatsAppOpens = [];
    window.open = url => { window.syntheticWhatsAppOpens.push(String(url)); return null; };
    if (sessionStorage.getItem("synthetic-fixture-seeded")) return;
    localStorage.setItem("lucebianca:cart:v1", JSON.stringify([item]));
    localStorage.setItem("lucebianca:cookie-consent:v1", "synthetic-acknowledgement");
    if (signedIn) localStorage.setItem("lucebianca:customer:session:v1", JSON.stringify({ token: "synthetic-expired-access",
      user: { id: 99, name: "Synthetic buyer", email: "buyer@example.test", phone: null, email_verified: true, created_at: "2026-10-24" } }));
    sessionStorage.setItem("synthetic-fixture-seeded", "1");
  }, { item: fixtureItem, signedIn: options.signedIn ?? false });
  await context.route("**/*", async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (!url.pathname.startsWith("/api/")) {
      if (url.origin === base) return route.continue();
      return route.fulfill({ status: 204, body: "" });
    }
    const respond = (body, status = 200) => route.fulfill({ status, contentType: "application/json",
      headers: { "Access-Control-Allow-Origin": base, "Access-Control-Allow-Credentials": "true",
        "Access-Control-Allow-Headers": "Content-Type, Authorization, X-CSRF-Token, Idempotency-Key", "Access-Control-Allow-Methods": "GET, POST, OPTIONS" },
      body: JSON.stringify(body) });
    if (request.method() === "OPTIONS") return respond({});
    if (url.pathname === "/api/csrf-token") return respond({ csrf_token: "synthetic-csrf" });
    if (url.pathname === "/api/settings/public") return respond({ data: { shipping_cities: JSON.stringify([{ city: "Test city", cost: "10.00" }]), payment_cod_enabled: "1",
      payment_whatsapp_enabled: "1", payment_card_enabled: "1", whatsapp_number: state.whatsappNumber } });
    if (url.pathname === "/api/payments/config") return respond({ data: { provider: "stripe", card_enabled: true, card_configured: true, card_available: true } });
    if (url.pathname === "/api/account") return respond({ error: "Your session has ended." }, 401);
    if (url.pathname === "/api/auth/refresh") return respond({ error: "Your session has ended." }, 401);
    if (url.pathname === "/api/cart") {
      state.cartCalls += 1;
      if (state.delayCart) await new Promise(resolve => setTimeout(resolve, state.delayCart));
      const payload = request.postDataJSON();
      const code = payload.coupon_code?.toUpperCase() ?? null;
      const quote = quoteFor(payload.items, state.price, state.shipping, code);
      return respond({ data: { valid: true, quote, lines: payload.items.map(item => ({ ...item,
        product_id: 1, product_name: "Synthetic tee", unit_price: state.price.toFixed(2), stock_quantity: 100,
        requested_quantity: item.quantity, available: true, price_changed: item.unit_price !== undefined && item.unit_price !== state.price })) } });
    }
    if (url.pathname === "/api/orders") {
      const payload = request.postDataJSON();
      const key = request.headers()["idempotency-key"];
      state.orders.push({ payload, key });
      check(typeof key === "string" && /^[0-9a-f-]{36}$/i.test(key), "Checkout must send a persistent idempotency UUID.");
      check(payload.expected_quote?.total_amount !== undefined, "Checkout must send the displayed authoritative quote.");
      if (state.onOrder) {
        const result = await state.onOrder({ payload, key, route });
        if (result === "aborted") return;
        if (result) return respond(result.body, result.status);
      }
      const order = orderFor(payload);
      serverOrders.set(order.id, order);
      return respond({ data: order }, 201);
    }
    state.unhandled.push(url.pathname);
    return respond({ error: "Unhandled synthetic API route." }, 501);
  });
  const page = await context.newPage();
  try {
    await page.goto(`${base}/checkout`);
    await page.getByRole("heading", { name: "Checkout", exact: true }).waitFor();
    await page.getByLabel("City", { exact: true }).selectOption({ label: "Test city" });
    await until(async () => options.signedIn
      ? await page.getByRole("alert").filter({ hasText: "Your session has ended" }).count() > 0
      : await page.getByRole("button", { name: "Place order — pay on delivery", exact: true }).isEnabled(), "Checkout did not finish loading the synthetic quote.");
    await action(page, state);
    check(state.unhandled.length === 0, "Browser contacted an unhandled API route.");
    cases += 1;
    process.stdout.write(`PASS ${name}\n`);
  } finally { await context.close(); }
}
async function fill(page) {
  for (const [label, value] of [["Full name", "Synthetic buyer"], ["Phone", "0600000000"], ["Email", "buyer@example.test"],
    ["Shipping address", "Synthetic test address"], ["Postal code", "00000"]]) {
    await page.getByLabel(label, { exact: true }).fill(value);
  }
}
function submit(page) { return page.getByRole("button", { name: "Place order — pay on delivery", exact: true }).click(); }
async function storedCart(page) {
  return page.evaluate(key => { const stored = JSON.parse(localStorage.getItem(key)); return Array.isArray(stored) ? { items: stored } : stored; }, cartStorage);
}

try {
  browser = await chromium.launch({ executablePath, headless: true });
  await scenario("authoritative quote, duplicate guard, cart snapshot and historical confirmation", async (page, state) => {
    check((await storedCart(page)).items[0].unit_price === 25, "Live prices must replace the stored cart price.");
    check(await page.getByRole("radio", { name: /Order via WhatsApp/ }).count() === 0, "Placeholder WhatsApp recipients must be unavailable.");
    await fill(page);
    let release;
    const gate = new Promise(resolve => { release = resolve; });
    state.delayCart = 200;
    state.onOrder = async () => { await gate; return null; };
    await page.getByRole("button", { name: "Place order — pay on delivery", exact: true }).evaluate(button => {
      button.form.requestSubmit(); button.form.requestSubmit();
    });
    await until(() => state.orders.length === 1, "Duplicate-guard request did not arrive.");
    await page.evaluate(({ key, item }) => {
      const stored = JSON.parse(localStorage.getItem(key));
      stored.items[0].quantity = 3;
      stored.items.push({ ...item, variant_id: 202, quantity: 2, line_id: "unrelated-new-line" });
      localStorage.setItem(key, JSON.stringify(stored));
    }, { key: cartStorage, item: fixtureItem });
    release();
    await page.waitForURL(/\/order-confirmation\?/);
    await page.getByRole("heading", { name: /Thank you/ }).waitFor();
    check(state.orders.length === 1, "Rapid submissions must create only one order request.");
    let cart = await storedCart(page);
    check(cart.items.find(item => item.variant_id === 101)?.quantity === 2
      && cart.items.find(item => item.variant_id === 202)?.quantity === 2, "Purchase completion must preserve added quantities and unrelated lines.");
    await page.reload();
    await page.getByRole("heading", { name: /Thank you/ }).waitFor();
    cart = await storedCart(page);
    check(cart.items.length === 2 && cart.items[0].quantity === 2, "Reopening a valid historical confirmation must preserve the new cart.");
  });

  await scenario("changed quote requires explicit confirmation", async (page, state) => {
    await fill(page);
    state.price = 30;
    await submit(page);
    await page.getByRole("status").filter({ hasText: "Your order total or cart changed" }).waitFor();
    check(state.orders.length === 0, "A changed quote must not place an order automatically.");
    await submit(page);
    await page.waitForURL(/\/order-confirmation\?/);
    check(state.orders[0].payload.expected_quote.total_amount === "40.00", "Explicit confirmation must submit the new server total.");
  });

  await scenario("transactional quote conflict requires another submit and new intent key", async (page, state) => {
    await fill(page);
    state.onOrder = async () => {
      if (state.orders.length !== 1) return null;
      state.price = 35;
      return { status: 409, body: { error: "Quote changed.", code: "quote_changed", quote: quoteFor([{ variant_id: 101, quantity: 1 }], 35) } };
    };
    await submit(page);
    await page.getByRole("status").filter({ hasText: "Your order total changed" }).waitFor();
    check(state.orders.length === 1, "A locked quote conflict must wait for another explicit submit.");
    await submit(page);
    await page.waitForURL(/\/order-confirmation\?/);
    check(state.orders.length === 2 && state.orders[0].key !== state.orders[1].key
      && state.orders[1].payload.expected_quote.total_amount === "45.00", "A revised accepted quote must have a new intent key.");
  });

  await scenario("ambiguous response reload replays the original request before validation", async (page, state) => {
    await fill(page);
    state.onOrder = async ({ payload, route }) => {
      if (state.orders.length !== 1) return null;
      serverOrders.set(701, orderFor(payload));
      await route.abort("failed");
      return "aborted";
    };
    await submit(page);
    await page.getByRole("button", { name: "Check previous order", exact: true }).waitFor();
    const original = state.orders[0];
    const calls = state.cartCalls;
    state.price = 49;
    state.shipping = 17;
    await page.evaluate(({ key, item }) => {
      const stored = JSON.parse(localStorage.getItem(key));
      stored.items[0].quantity = 4;
      stored.items.push({ ...item, variant_id: 202, quantity: 2, line_id: "added-after-uncertain-order" });
      localStorage.setItem(key, JSON.stringify(stored));
    }, { key: cartStorage, item: fixtureItem });
    await page.reload();
    const retry = page.getByRole("button", { name: "Check previous order", exact: true });
    await retry.waitFor();
    check(state.cartCalls === calls, "Recovery must not revalidate already-reserved stock before replay.");
    await retry.click();
    await page.waitForURL(/\/order-confirmation\?/);
    check(state.orders.length === 2 && state.orders[1].key === original.key
      && JSON.stringify(state.orders[1].payload) === JSON.stringify(original.payload), "Reload recovery must replay the identical original request and key.");
    check(await page.evaluate(key => sessionStorage.getItem(key) === null, attemptStorage), "Confirmed checkout must clear its recovery record.");
    const remaining = (await storedCart(page)).items;
    check(remaining.find(item => item.variant_id === 101)?.quantity === 3
      && remaining.find(item => item.variant_id === 202)?.quantity === 2,
    "Ambiguous-response recovery must preserve subsequent cart changes while consuming the original snapshot.");
  });

  await scenario("coupon totals come from the server", async (page, state) => {
    await fill(page);
    await page.getByLabel("Coupon code", { exact: true }).fill("SAVE10");
    await page.getByRole("button", { name: "Apply", exact: true }).click();
    await page.getByRole("button", { name: "Remove", exact: true }).waitFor();
    await submit(page);
    await page.waitForURL(/\/order-confirmation\?/);
    check(state.orders[0].payload.coupon_code === "SAVE10"
      && state.orders[0].payload.expected_quote.discount_amount === "2.50"
      && state.orders[0].payload.expected_quote.shipping_cost === "10.00", "Coupon and shipping totals must use the authoritative quote, not public estimates.");
  });

  await scenario("expired customer authentication cannot silently become guest checkout", async (page, state) => {
    check(await page.getByRole("link", { name: "Sign in", exact: true }).count() > 0, "An expired customer must receive a sign-in recovery action.");
    check(!(await page.getByRole("button", { name: "Place order — pay on delivery", exact: true }).isEnabled())
      && state.orders.length === 0, "An unverified saved customer session must block order placement.");
  }, { signedIn: true });

  await scenario("WhatsApp refetch uses the current validated recipient", async (page, state) => {
    await fill(page);
    await page.getByRole("radio", { name: /Order via WhatsApp/ }).check();
    state.onOrder = async () => { state.whatsappNumber = "+212 600 000 002"; return null; };
    await page.getByRole("button", { name: "Send order via WhatsApp", exact: true }).click();
    await page.waitForURL(/\/order-confirmation\?/);
    const opens = await page.evaluate(() => window.syntheticWhatsAppOpens);
    check(state.orders.length === 1 && state.orders[0].payload.payment_method === "whatsapp", "WhatsApp recipient refresh must not repeat order creation.");
    check(opens.length === 1 && new URL(opens[0]).pathname === "/212600000002", "WhatsApp must use the newly validated recipient rather than the mounted settings.");
  }, { whatsappNumber: "+212 600 000 001" });

  await scenario("unavailable WhatsApp recipient keeps the saved order without sharing data", async (page, state) => {
    await fill(page);
    await page.getByRole("radio", { name: /Order via WhatsApp/ }).check();
    state.onOrder = async () => { state.whatsappNumber = "abc212600000002"; return null; };
    await page.getByRole("button", { name: "Send order via WhatsApp", exact: true }).click();
    await page.waitForURL(/whatsapp=unavailable/);
    await page.getByText("Your order is saved. WhatsApp is currently unavailable; the store will contact you using the details above.").waitFor();
    check(state.orders.length === 1 && (await page.evaluate(() => window.syntheticWhatsAppOpens)).length === 0,
      "An invalid refreshed recipient must not receive order data or repeat order creation.");
  }, { whatsappNumber: "+212 600 000 001" });
  process.stdout.write(`Checkout browser regressions: ${cases} cases, ${assertions} assertions passed.\n`);
} finally {
  if (browser) await browser.close();
  await new Promise(resolve => fixtureApi.close(resolve));
}
