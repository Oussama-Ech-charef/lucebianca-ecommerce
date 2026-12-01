// Rendered keyboard + accessibility-tree checks for the shared modal lifecycle.
// Run against an isolated Next dev server; every API response is synthetic.
// No database, payment provider, mailer, or production account is contacted.
import { chromium } from "playwright-core";
import { createServer } from "node:http";
import { existsSync } from "node:fs";

const base = process.env.LB_BROWSER_BASE_URL ?? "http://127.0.0.1:3010";
if (!["127.0.0.1", "localhost"].includes(new URL(base).hostname)) {
  throw new Error("A loopback test server is required.");
}
const executablePath = process.env.LB_BROWSER_EXECUTABLE ?? "C:/Program Files/Google/Chrome/Application/chrome.exe";
if (!existsSync(executablePath)) {
  throw new Error("An installed browser is required; this suite never downloads one.");
}

const CART_KEY = "lucebianca:cart:v1";
const ADMIN_KEY = "lucebianca:admin:session:v1";
const adminToken = `header.${Buffer.from(
  JSON.stringify({ exp: Math.floor(Date.now() / 1000) + 3600 }),
).toString("base64url")}.synthetic`;
const fixtureItem = {
  variant_id: 101,
  product_id: 1,
  product_slug: "synthetic-tee",
  product_name: "Synthetic tee",
  image_url: null,
  size: "M",
  color: "White",
  sku: "SYNTHETIC-101",
  unit_price: 20,
  stock_quantity: 100,
  quantity: 1,
};
const customer = {
  id: 1,
  name: "Synthetic Customer",
  email: "customer@example.test",
  phone: "+212600000000",
  email_verified: 1,
  created_at: "2026-10-01 10:00:00",
};
const message = {
  id: 1,
  name: "Synthetic Sender",
  email: "sender@example.test",
  message: "Synthetic message body.",
  is_read: 0,
  created_at: "2026-10-02 11:00:00",
};
const product = {
  id: 1,
  name: "Synthetic Product",
  slug: "synthetic-product",
  base_price: "99.00",
  sale_price: null,
  is_active: 1,
  category_id: 1,
  created_at: "2026-10-03 12:00:00",
};
const category = {
  id: 1,
  name: "Synthetic Category",
  slug: "synthetic-category",
  created_at: "2026-10-04 13:00:00",
};
const review = {
  id: 1,
  product_id: 1,
  product_name: "Synthetic Product",
  product_slug: "synthetic-product",
  user_id: null,
  user_name: "Synthetic Reviewer",
  rating: 5,
  comment: "Synthetic review.",
  is_approved: 0,
  created_at: "2026-10-05 14:00:00",
};
const meta = (page = 1, perPage = 20, total = 1) => ({
  page,
  per_page: perPage,
  total,
  pages: Math.max(1, Math.ceil(total / perPage)),
});
const order = {
  id: 701,
  user_id: null,
  status: "pending",
  payment_status: "pending",
  payment_method: "cod",
  customer_name: "Synthetic Customer",
  phone: "+212600000000",
  email: "customer@example.test",
  shipping_address: "Synthetic test address",
  city: "Test city",
  postal_code: "00000",
  subtotal_amount: "99.00",
  discount_amount: "0.00",
  shipping_cost: "10.00",
  total_amount: "109.00",
  coupon_id: null,
  coupon_code: null,
  created_at: "2026-10-06 15:00:00",
  items: [
    {
      id: 1,
      product_variant_id: 101,
      quantity: 1,
      price_at_purchase: "99.00",
      size: "M",
      color: "White",
      sku: "SYNTHETIC-101",
      product_id: 1,
      product_name: "Synthetic Product",
      product_slug: "synthetic-product",
      image_url: null,
    },
  ],
};

let assertions = 0;
let cases = 0;

function check(condition, label) {
  assertions += 1;
  if (!condition) throw new Error(label);
}

async function until(predicate, label) {
  const end = Date.now() + 15000;
  while (Date.now() < end) {
    if (await predicate()) return;
    await new Promise((resolve) => setTimeout(resolve, 40));
  }
  throw new Error(label);
}

// Server-side renders (home page) read the public API from Next, not the page
// route layer. Keep only those fixtures; browser requests are intercepted.
const fixtureApi = createServer((request, response) => {
  const url = new URL(request.url, "http://127.0.0.1:9099");
  const respond = (body, status = 200) => {
    response.writeHead(status, { "Content-Type": "application/json" });
    response.end(JSON.stringify(body));
  };
  if (url.pathname === "/api/products/new-arrivals" || url.pathname === "/api/products/special-offers") {
    return respond({ data: [] });
  }
  if (url.pathname === "/api/categories") {
    return respond({ data: [{ id: 1, name: "Tees", slug: "tees", created_at: "2026-10-01 10:00:00" }] });
  }
  if (url.pathname === "/api/settings/public") {
    return respond({ data: { shipping_cost: "10.00", payment_cod_enabled: "1", whatsapp_number: "212600000000" } });
  }
  return respond({ error: "Synthetic resource not found." }, 404);
});
await new Promise((resolve, reject) => {
  fixtureApi.once("error", reject);
  fixtureApi.listen(9099, "127.0.0.1", resolve);
});

let browser;

async function scenario(name, options, action) {
  const context = await browser.newContext({ viewport: options.viewport });
  const state = {
    unhandled: [],
    pageErrors: [],
    authFailures: [],
    mutations: [],
    requests: [],
    order: JSON.parse(JSON.stringify(order)),
  };
  await context.addInitScript(
    ({ withCart, withAdmin, cartKey, adminKey, item, session }) => {
      if (sessionStorage.getItem("dialog-fixture-seeded")) return;
      if (withCart) localStorage.setItem(cartKey, JSON.stringify([item]));
      else localStorage.removeItem(cartKey);
      if (withAdmin) localStorage.setItem(adminKey, JSON.stringify(session));
      else localStorage.removeItem(adminKey);
      sessionStorage.setItem("dialog-fixture-seeded", "1");
    },
    {
      withCart: options.cart ?? false,
      withAdmin: options.admin ?? false,
      cartKey: CART_KEY,
      adminKey: ADMIN_KEY,
      item: fixtureItem,
      session: {
        token: adminToken,
        admin: { id: 1, name: "Synthetic Admin", email: "admin@example.test", role: "admin", created_at: "2026-01-01" },
      },
    },
  );
  if (options.admin) {
    await context.addCookies([{ name: "lb_admin_session", value: adminToken, url: base }]);
  }

  await context.route("**/*", async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (!url.pathname.startsWith("/api/")) {
      if (url.origin === base) return route.continue();
      return route.fulfill({ status: 204, body: "" });
    }
    const respond = (body, status = 200) =>
      route.fulfill({
        status,
        contentType: "application/json",
        headers: {
          "Access-Control-Allow-Origin": base,
          "Access-Control-Allow-Credentials": "true",
          "Access-Control-Allow-Headers": "Content-Type, Authorization, X-CSRF-Token, Idempotency-Key",
          "Access-Control-Allow-Methods": "GET, POST, PUT, DELETE, OPTIONS",
        },
        body: JSON.stringify(body),
      });

    if (request.method() === "OPTIONS") return respond({});
    state.requests.push(`${request.method()} ${url.pathname}`);
    if (url.pathname === "/api/csrf-token") return respond({ csrf_token: "synthetic-csrf" });

    if (url.pathname.startsWith("/api/admin/")) {
      if (request.headers()["authorization"] !== `Bearer ${adminToken}`) {
        state.authFailures.push(`${request.method()} ${url.pathname}`);
        return respond({ error: "Unauthorized" }, 401);
      }
    }

    if (url.pathname === "/api/settings/public") {
      return respond({
        data: {
          shipping_cost: "10.00",
          payment_cod_enabled: "1",
          payment_whatsapp_enabled: "1",
          payment_card_enabled: "0",
          whatsapp_number: "212600000000",
        },
      });
    }
    if (url.pathname === "/api/categories") {
      return respond({ data: [{ id: 1, name: "Tees", slug: "tees", created_at: "2026-10-01 10:00:00" }] });
    }
    if (url.pathname === "/api/products") return respond({ data: [] });

    if (url.pathname === "/api/admin/auth/me") {
      return respond({ data: { id: 1, name: "Synthetic Admin", email: "admin@example.test", role: "admin", created_at: "2026-01-01" } });
    }
    if (url.pathname === "/api/admin/auth/logout" && request.method() === "POST") {
      state.mutations.push({ method: "POST", path: url.pathname, csrf: request.headers()["x-csrf-token"] });
      return respond({ data: null });
    }

    if (url.pathname === "/api/admin/orders" && request.method() === "GET") {
      return respond({ data: [{ ...state.order, item_count: state.order.items.length }], meta: meta() });
    }
    if (url.pathname === "/api/admin/orders/701" && request.method() === "GET") {
      return respond({ data: state.order });
    }
    if (url.pathname === "/api/admin/orders/701" && request.method() === "PUT") {
      const payload = request.postDataJSON();
      state.mutations.push({ method: "PUT", path: url.pathname, body: payload, csrf: request.headers()["x-csrf-token"] });
      if (payload.status) state.order.status = payload.status;
      if (payload.payment_status) state.order.payment_status = payload.payment_status;
      return respond({ data: state.order });
    }

    if (url.pathname === "/api/admin/customers" && request.method() === "GET") {
      return respond({ data: [customer], meta: meta() });
    }
    if (url.pathname === "/api/admin/customers/1" && request.method() === "GET") {
      return respond({
        data: {
          ...customer,
          orders: [{ id: 701, customer_name: customer.name, total_amount: "109.00", status: "pending", payment_status: "pending", payment_method: "cod", created_at: order.created_at }],
          orders_meta: meta(1, 12, 1),
        },
      });
    }

    if (url.pathname === "/api/admin/messages" && request.method() === "GET") {
      return respond({ data: [message], meta: meta() });
    }
    if (url.pathname === "/api/admin/products" && request.method() === "GET") {
      return respond({ data: [product], meta: meta() });
    }
    if (url.pathname === "/api/admin/products/1" && request.method() === "GET") {
      return respond({
        data: {
          ...product,
          description: "Synthetic description.",
          variants: [{ id: 101, size: "M", color: "White", sku: "SYNTHETIC-101", price: "99.00", stock_quantity: 100 }],
        },
      });
    }
    if (url.pathname === "/api/admin/categories" && request.method() === "GET") {
      return respond({ data: [category] });
    }
    if (url.pathname === "/api/admin/sizes" && request.method() === "GET") {
      return respond({ data: [{ id: 1, name: "M", created_at: "2026-10-01 10:00:00" }] });
    }
    if (url.pathname === "/api/admin/colors" && request.method() === "GET") {
      return respond({ data: [{ id: 1, name: "White", created_at: "2026-10-01 10:00:00" }] });
    }
    if (url.pathname === "/api/admin/reviews" && request.method() === "GET") {
      return respond({ data: [review], meta: meta() });
    }

    state.unhandled.push(`${request.method()} ${url.pathname}`);
    return respond({ error: "Unhandled synthetic API route." }, 501);
  });

  const page = await context.newPage();
  page.on("pageerror", (error) => state.pageErrors.push(error.message));
  try {
    await action(page, state);
    check(state.unhandled.length === 0, `Browser contacted unhandled API routes: ${state.unhandled.join(", ")}`);
    check(state.authFailures.length === 0, `Admin API calls lacked the session token: ${state.authFailures.join(", ")}`);
    check(state.pageErrors.length === 0, `Page errors: ${state.pageErrors.join(" | ")}`);
    cases += 1;
    process.stdout.write(`PASS ${name}\n`);
  } finally {
    await context.close();
  }
}

async function goto(page, path) {
  await page.goto(`${base}${path}`, { waitUntil: "domcontentloaded" });
}

async function waitForStorefrontHydration(page) {
  // The cart badge only appears after useSyncExternalStore hydrates, so it is
  // a reliable signal that the header's client handlers are attached.
  await page
    .locator('button[aria-label="Open cart"]')
    .getByText("1", { exact: true })
    .waitFor({ state: "visible" });
}

async function waitForAdminHydration(state) {
  await until(
    () => state.requests.some((request) => request.includes("/api/admin/auth/me")),
    "The admin shell did not verify its session (client hydration did not complete).",
  );
}

async function openDialog(page, trigger, name) {
  await trigger.waitFor();
  await trigger.focus();
  check(
    await trigger.evaluate((element) => document.activeElement === element),
    `The trigger for "${name}" could not be focused.`,
  );
  await page.keyboard.press("Enter");
  const dialog = page.getByRole("dialog", { name, exact: true });
  await dialog.waitFor({ state: "visible" });
  check((await dialog.getAttribute("aria-modal")) === "true", `"${name}" is missing aria-modal="true".`);
  await until(
    () => dialog.evaluate((element) => element.contains(document.activeElement)),
    `Initial focus did not enter "${name}".`,
  );
  return dialog;
}

async function assertModalShell(page, dialog, backdropLabel) {
  check(
    (await page.evaluate(() => document.body.style.overflow)) === "hidden",
    "Body scroll was not locked while the dialog was open.",
  );
  const backdrop = page.locator(`button[aria-label="${backdropLabel}"][aria-hidden="true"]`);
  check((await backdrop.count()) === 1, `Backdrop for "${backdropLabel}" is missing aria-hidden.`);
  check((await backdrop.getAttribute("tabindex")) === "-1", `Backdrop for "${backdropLabel}" is still in the tab order.`);
}

async function assertBackgroundInert(page, trigger) {
  const inertState = await trigger.evaluate((element) => ({
    inert: Boolean(element.closest("[inert]")),
    ariaHidden: Boolean(element.closest('[aria-hidden="true"]')),
  }));
  check(inertState.inert, "Background content is not inert while the dialog is open.");
  check(inertState.ariaHidden, "Background content is still exposed to assistive technology.");
  await trigger.evaluate((element) => element.focus());
  await page.waitForTimeout(60);
  check(
    await trigger.evaluate((element) => document.activeElement !== element),
    "An inert background control accepted programmatic focus.",
  );
}

async function assertTabContained(page, dialog) {
  const selector =
    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
  const count = await dialog.evaluate((element, query) => element.querySelectorAll(query).length, selector);
  check(count >= 1, "Dialog has no focusable content; the focusable-first path was not exercised.");
  for (let index = 0; index < count + 2; index += 1) {
    await page.keyboard.press("Tab");
    check(
      await dialog.evaluate((element) => element.contains(document.activeElement)),
      `Tab press ${index + 1} escaped the dialog.`,
    );
  }
  for (let index = 0; index < count + 2; index += 1) {
    await page.keyboard.press("Shift+Tab");
    check(
      await dialog.evaluate((element) => element.contains(document.activeElement)),
      `Shift+Tab press ${index + 1} escaped the dialog.`,
    );
  }
}

async function assertScrollLocked(page) {
  const before = await page.evaluate(() => window.scrollY);
  await page.mouse.move(4, 4);
  await page.mouse.wheel(0, 800);
  await page.waitForTimeout(150);
  const after = await page.evaluate(() => window.scrollY);
  check(before === after, "The page scrolled behind the open dialog.");
}

async function assertEscapeRestores(page, dialog, trigger) {
  await page.keyboard.press("Escape");
  await dialog.waitFor({ state: "hidden" });
  await until(
    () => trigger.evaluate((element) => document.activeElement === element),
    "Escape did not restore focus to the trigger.",
  );
  check(
    (await page.evaluate(() => document.body.style.overflow)) === "",
    "Body scroll was not restored after closing.",
  );
  check(
    await trigger.evaluate((element) => !element.closest("[inert]")),
    "Background content stayed inert after closing.",
  );
}

try {
  browser = await chromium.launch({ executablePath, headless: true });

  await scenario(
    "desktop cart drawer: semantics, initial focus, Tab loop, cart action, Escape and backdrop",
    { viewport: { width: 1280, height: 960 }, cart: true },
    async (page) => {
      await goto(page, "/");
      await waitForStorefrontHydration(page);
      const trigger = page.getByRole("button", { name: "Open cart", exact: true });
      const triggerHandle = await trigger.elementHandle();
      const dialog = await openDialog(page, trigger, "Shopping cart");
      await assertModalShell(page, dialog, "Close cart");
      await assertBackgroundInert(page, triggerHandle);
      await assertScrollLocked(page);
      await assertTabContained(page, dialog);

      const increase = dialog.getByRole("button", { name: "Increase Synthetic tee quantity", exact: true });
      await increase.focus();
      await page.keyboard.press("Enter");
      await until(
        () => dialog.locator('span[aria-label="Quantity"]').innerText().then((text) => text.trim() === "2"),
        "The cart quantity action did not update inside the dialog.",
      );

      await assertEscapeRestores(page, dialog, triggerHandle);

      const stored = await page.evaluate((key) => JSON.parse(localStorage.getItem(key)), CART_KEY);
      check(stored.items[0].quantity === 2, "The cart action did not persist to localStorage.");

      const reopened = await openDialog(page, trigger, "Shopping cart");
      const backdrop = page.locator('button[aria-label="Close cart"][aria-hidden="true"]');
      await backdrop.click({ position: { x: 80, y: 120 } });
      await reopened.waitFor({ state: "hidden" });
      await until(
        () => triggerHandle.evaluate((element) => document.activeElement === element),
        "Backdrop close did not restore focus to the trigger.",
      );
      check(
        (await page.evaluate(() => document.body.style.overflow)) === "",
        "Backdrop close did not restore body scroll.",
      );
    },
  );

  await scenario(
    "mobile header drawer: semantics, Tab loop, Escape, responsive cleanup",
    { viewport: { width: 390, height: 844 }, cart: true },
    async (page) => {
      await goto(page, "/");
      await waitForStorefrontHydration(page);
      const trigger = page.getByRole("button", { name: "Open menu", exact: true });
      const triggerHandle = await trigger.elementHandle();
      const dialog = await openDialog(page, trigger, "Mobile");
      await assertModalShell(page, dialog, "Close menu");
      await assertBackgroundInert(page, triggerHandle);
      await assertScrollLocked(page);
      await assertTabContained(page, dialog);
      await assertEscapeRestores(page, dialog, triggerHandle);

      const reopened = await openDialog(page, trigger, "Mobile");
      await page.setViewportSize({ width: 1280, height: 960 });
      await reopened.waitFor({ state: "hidden" });
      await until(
        () => page.evaluate(() => document.body.style.overflow === ""),
        "Resizing to desktop left the body scroll-locked.",
      );
      check(
        await triggerHandle.evaluate((element) => !element.closest("[inert]")),
        "Resizing to desktop left the header inert.",
      );
    },
  );

  await scenario(
    "admin mobile drawer: semantics, Tab loop, Escape, logout action",
    { viewport: { width: 390, height: 844 }, admin: true },
    async (page, state) => {
      await goto(page, "/admin/orders");
      await page.getByRole("heading", { name: "Orders", exact: true }).waitFor();
      await waitForAdminHydration(state);
      const trigger = page.getByRole("button", { name: "Open menu", exact: true });
      const triggerHandle = await trigger.elementHandle();
      const dialog = await openDialog(page, trigger, "Mobile admin");
      await assertModalShell(page, dialog, "Close menu");
      await assertBackgroundInert(page, triggerHandle);
      await assertTabContained(page, dialog);
      await assertEscapeRestores(page, dialog, triggerHandle);

      const reopened = await openDialog(page, trigger, "Mobile admin");
      await reopened.getByRole("button", { name: "Log out", exact: true }).click();
      const logoutConfirm = page.getByRole("dialog", { name: "Confirm sign out", exact: true });
      await logoutConfirm.waitFor({ state: "visible" });
      await logoutConfirm.getByRole("button", { name: "Confirm", exact: true }).click();
      await page.waitForURL(/\/admin\/login$/);
      await until(
        () => page.evaluate(() => document.body.style.overflow === ""),
        "Logging out from the drawer left the body scroll-locked.",
      );
      const logout = state.mutations.find((entry) => entry.path === "/api/admin/auth/logout");
      check(Boolean(logout), "Logout did not call the admin logout endpoint.");
      check(logout.csrf === "synthetic-csrf", "Logout did not send the CSRF token.");
    },
  );

  await scenario(
    "admin customers dialog: semantics, initial focus, Tab loop, Escape, Close action",
    { viewport: { width: 1280, height: 960 }, admin: true },
    async (page, state) => {
      await goto(page, "/admin/customers");
      await page.getByRole("heading", { name: "Customers", exact: true }).waitFor();
      await waitForAdminHydration(state);
      const trigger = page.getByRole("button", { name: "View", exact: true }).first();
      await trigger.waitFor();
      const triggerHandle = await trigger.elementHandle();
      const dialog = await openDialog(page, trigger, "Synthetic Customer");
      await dialog.getByText("Orders (1)").waitFor();
      await assertModalShell(page, dialog, "Close customer details");
      await assertBackgroundInert(page, triggerHandle);
      await assertScrollLocked(page);
      await assertTabContained(page, dialog);
      await assertEscapeRestores(page, dialog, triggerHandle);

      const reopened = await openDialog(page, trigger, "Synthetic Customer");
      await reopened.getByRole("button", { name: "Close", exact: true }).click();
      await reopened.waitFor({ state: "hidden" });
      await until(
        () => triggerHandle.evaluate((element) => document.activeElement === element),
        "Close button did not restore focus to the trigger.",
      );
    },
  );

  await scenario(
    "admin messages dialog: semantics, Tab loop, Escape, Close action",
    { viewport: { width: 1280, height: 960 }, admin: true },
    async (page, state) => {
      await goto(page, "/admin/messages");
      await page.getByRole("heading", { name: "Contact Messages", exact: true }).waitFor();
      await waitForAdminHydration(state);
      const trigger = page.getByRole("button", { name: "View", exact: true }).first();
      await trigger.waitFor();
      const triggerHandle = await trigger.elementHandle();
      const dialog = await openDialog(page, trigger, "Synthetic Sender");
      await assertModalShell(page, dialog, "Close message details");
      await assertBackgroundInert(page, triggerHandle);
      await assertTabContained(page, dialog);
      await assertEscapeRestores(page, dialog, triggerHandle);

      const reopened = await openDialog(page, trigger, "Synthetic Sender");
      await reopened.getByRole("button", { name: "Close", exact: true }).last().click();
      await reopened.waitFor({ state: "hidden" });
      await until(
        () => triggerHandle.evaluate((element) => document.activeElement === element),
        "Close button did not restore focus to the message trigger.",
      );
    },
  );

  await scenario(
    "admin orders dialog: semantics, Tab loop, status action, Escape",
    { viewport: { width: 1280, height: 960 }, admin: true },
    async (page, state) => {
      await goto(page, "/admin/orders");
      await page.getByRole("heading", { name: "Orders", exact: true }).waitFor();
      await waitForAdminHydration(state);
      const trigger = page.getByRole("button", { name: "View", exact: true }).first();
      await trigger.waitFor();
      const triggerHandle = await trigger.elementHandle();
      const dialog = await openDialog(page, trigger, "Order #701");
      await assertModalShell(page, dialog, "Close order details");
      await assertBackgroundInert(page, triggerHandle);
      await assertScrollLocked(page);
      await assertTabContained(page, dialog);

      const status = dialog.getByLabel("Payment status for order #701", { exact: true });
      await status.selectOption("paid");
      await until(
        () => state.mutations.some((entry) => entry.method === "PUT" && entry.body?.payment_status === "paid"),
        "The in-dialog payment action did not reach the API.",
      );
      await until(
        () => status.inputValue().then((value) => value === "paid"),
        "The payment status did not update inside the dialog.",
      );
      check(await dialog.isVisible(), "The order dialog closed after an in-dialog action.");
      check(
        await dialog.evaluate((element) => element.contains(document.activeElement)),
        "Focus left the order dialog after an in-dialog action.",
      );
      check(
        state.mutations.find((entry) => entry.method === "PUT")?.csrf === "synthetic-csrf",
        "The order update did not send the CSRF token.",
      );
      await assertEscapeRestores(page, dialog, triggerHandle);
    },
  );

  await scenario(
    "admin products dialog: single-focusable loop, Escape, empty-panel fallback",
    { viewport: { width: 1280, height: 960 }, admin: true },
    async (page, state) => {
      await goto(page, "/admin/products");
      await page.getByRole("heading", { name: "Products", exact: true }).waitFor();
      await waitForAdminHydration(state);
      const trigger = page.getByRole("button", { name: "View", exact: true }).first();
      await trigger.waitFor();
      const triggerHandle = await trigger.elementHandle();
      const dialog = await openDialog(page, trigger, "Synthetic Product");
      await dialog.getByText("Base price").waitFor();
      await assertModalShell(page, dialog, "Close product details");
      await assertBackgroundInert(page, triggerHandle);
      await assertTabContained(page, dialog);

      // Edge case: remove every focusable target in the rendered panel and
      // verify Tab falls back to the panel itself instead of escaping.
      await dialog.evaluate((element) => {
        element.querySelectorAll('a[href], button, input, select, textarea, [tabindex]:not([tabindex="-1"])').forEach((node) => node.remove());
      });
      await page.evaluate(() => {
        if (document.activeElement instanceof HTMLElement) document.activeElement.blur();
      });
      await page.keyboard.press("Tab");
      check(
        await dialog.evaluate((element) => document.activeElement === element),
        "An empty dialog panel did not receive the fallback focus.",
      );

      await page.keyboard.press("Escape");
      await dialog.waitFor({ state: "hidden" });
      check(
        (await page.evaluate(() => document.body.style.overflow)) === "",
        "Closing an empty dialog did not restore body scroll.",
      );
      await until(
        () => triggerHandle.evaluate((element) => document.activeElement === element),
        "Closing the empty dialog did not restore trigger focus.",
      );
    },
  );

  await scenario(
    "admin categories dialog: semantics, Tab loop, Escape",
    { viewport: { width: 1280, height: 960 }, admin: true },
    async (page, state) => {
      await goto(page, "/admin/categories");
      await page.getByRole("heading", { name: "Categories", exact: true }).waitFor();
      await waitForAdminHydration(state);
      const trigger = page.getByRole("button", { name: "View", exact: true }).first();
      await trigger.waitFor();
      const triggerHandle = await trigger.elementHandle();
      const dialog = await openDialog(page, trigger, "Synthetic Category");
      await dialog.getByRole("heading", { name: "Products in this category", exact: true }).waitFor();
      await assertModalShell(page, dialog, "Close category details");
      await assertBackgroundInert(page, triggerHandle);
      await assertTabContained(page, dialog);
      await assertEscapeRestores(page, dialog, triggerHandle);
    },
  );

  await scenario(
    "admin reviews dialog: single-focusable loop, Escape",
    { viewport: { width: 1280, height: 960 }, admin: true },
    async (page, state) => {
      await goto(page, "/admin/reviews");
      await page.getByRole("heading", { name: "Reviews", exact: true }).waitFor();
      await waitForAdminHydration(state);
      const trigger = page.getByRole("button", { name: "View", exact: true }).first();
      await trigger.waitFor();
      const triggerHandle = await trigger.elementHandle();
      const dialog = await openDialog(page, trigger, "Synthetic Product");
      await assertModalShell(page, dialog, "Close review details");
      await assertBackgroundInert(page, triggerHandle);
      await assertTabContained(page, dialog);
      await assertEscapeRestores(page, dialog, triggerHandle);
    },
  );

  process.stdout.write(`PASS ${cases} rendered dialog scenarios (${assertions} assertions)\n`);
} finally {
  if (browser) await browser.close();
  await new Promise((resolve) => fixtureApi.close(resolve));
}
