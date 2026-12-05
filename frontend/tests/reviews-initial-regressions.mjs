import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/app/product/[slug]/reviews.tsx", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, {
  compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, target: ts.ScriptTarget.ES2020 },
}).outputText;
const element = (type, props) => ({ type, props });
let requests = 0;
let requestedPath = "";
let updates = [];
let failPage = false;
let session = null;
let forceForm = false;
let stateIndex = 0;
const extraReview = { id: 2, rating: 4, comment: "Second page", created_at: "2026-09-01T00:00:00Z", user_name: null };
const dependencies = {
  react: { useState: (initial) => { const index = stateIndex++; const value = forceForm && index === 4 ? true : initial;
    return [value, (next) => { updates.push(typeof next === "function" ? next(value) : next); }]; }, useRef: (initial) => ({ current: initial }) },
  "react/jsx-runtime": { jsx: element, jsxs: element, Fragment: "fragment" },
  "@/lib/api": { ApiError: class extends Error {}, fetchCsrfToken: () => { requests++; },
    api: async (path) => { requests++; requestedPath = path; if (failPage) throw new Error("synthetic outage"); return { data: [extraReview], meta: { next_cursor: null } }; } },
  "@/lib/customer-auth": { useCustomerSession: () => session },
  "@/lib/customer-request": { customerRequest: async (path) => { requests++; requestedPath = path; return { data: { id: 9 } }; } },
  "@/components/toast": { useToast: () => ({ show() {}, success() {}, error() {}, info() {} }) },
  "@/components/floating-field": {
    FloatingInput: (props) => element("input", props),
    FloatingTextarea: (props) => element("textarea", props),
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
  return node && typeof node === "object" ? text(node.props?.children) : "";
}
const review = { id: 1, rating: 5, comment: "Synthetic review", created_at: "2026-10-01T00:00:00Z", user_name: "Reader" };
function render(props) { stateIndex = 0; return module.exports.default(props); }
const withReview = text(render({ slug: "fixture", reviews: [review], averageRating: 5 }));
assert.match(withReview, /1 review/);
assert.match(withReview, /Synthetic review/);
const empty = text(render({ slug: "fixture", reviews: [], averageRating: null }));
assert.match(empty, /No reviews yet/);
assert.equal(requests, 0, "Rendering supplied review data should not make another API request");
function findButton(node) {
  if (Array.isArray(node)) return node.map(findButton).find(Boolean);
  if (!node || typeof node !== "object") return null;
  if (node.type === "button" && node.props?.children === "Load more reviews") return node;
  return findButton(node.props?.children);
}
updates = [];
const paginated = render({ slug: "fixture", reviews: [review], averageRating: 5,
  reviewsMeta: { total: 2, next_cursor: "synthetic-cursor" } });
const loadMore = findButton(paginated);
assert.ok(loadMore);
loadMore.props.onClick();
for (let i = 0; i < 20 && !updates.some((value) => Array.isArray(value) && value.length === 2); i++) {
  await new Promise((resolve) => setTimeout(resolve, 1));
}
assert.equal(requests, 1);
assert.equal(requestedPath, "/api/products/fixture/reviews?before=synthetic-cursor");
assert.ok(updates.some((value) => Array.isArray(value) && value.length === 2 && value[1].id === 2));
assert.ok(updates.includes(null), "last review page clears the continuation cursor");
failPage = true;
updates = [];
const retryView = render({ slug: "fixture", reviews: [review], averageRating: 5,
  reviewsMeta: { total: 2, next_cursor: "retry-cursor" } });
findButton(retryView).props.onClick();
for (let i = 0; i < 20 && !updates.includes("Could not load more reviews. Please try again."); i++) await new Promise((resolve) => setTimeout(resolve, 1));
assert.ok(updates.includes("Could not load more reviews. Please try again."));
assert.equal(requestedPath, "/api/products/fixture/reviews?before=retry-cursor");

function findForm(node) {
  if (Array.isArray(node)) return node.map(findForm).find(Boolean);
  if (!node || typeof node !== "object") return null;
  if (node.type === "form") return node;
  return findForm(node.props?.children);
}
forceForm = true;
session = { token: "synthetic-access" };
updates = [];
const beforeSubmit = requests;
const form = findForm(render({ slug: "fixture", reviews: [review], averageRating: 5 }));
assert.ok(form, "Authenticated customer can open the review form.");
await form.props.onSubmit({ preventDefault() {} });
assert.equal(requests - beforeSubmit, 2, "Submit uses CSRF and review POST, without refetching product details.");
assert.equal(requestedPath, "/api/products/fixture/reviews");
assert.ok(updates.includes(true), "Moderated submission displays its success state.");
assert.ok(!updates.some((value) => Array.isArray(value) && value.some((entry) => entry.id === 9)), "Unapproved submission is not inserted into the public list.");
console.log("Product reviews initialize without a duplicate request and load a bounded continuation.");
