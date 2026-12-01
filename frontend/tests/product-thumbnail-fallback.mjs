import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/components/product-thumbnail.tsx", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, {
  compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX },
}).outputText;

function load(initialFailedSrc = null) {
  let state = initialFailedSrc;
  const module = { exports: {} };
  const jsx = (type, props) => ({ type, props });
  vm.runInNewContext(compiled, {
    module,
    exports: module.exports,
    require(name) {
      if (name === "react") return { useState: () => [state, (value) => { state = value; }] };
      if (name === "react/jsx-runtime") return { jsx, jsxs: jsx };
      if (name === "next/image") return { default: "next-image" };
      throw new Error(`Unexpected dependency: ${name}`);
    },
  });
  return { ProductThumbnail: module.exports.default, state: () => state };
}

const props = {
  src: "https://example.invalid/missing.jpg",
  alt: "Oussama",
  fallbackText: "O",
  width: 72,
  height: 72,
  imageClassName: "image-class",
  fallbackClassName: "fallback-class",
};

const initial = load();
const image = initial.ProductThumbnail(props);
assert.equal(image.type, "next-image");
assert.equal(typeof image.props.onError, "function");
image.props.onError();
assert.equal(initial.state(), props.src, "a failed source must be remembered");

const failed = load(props.src);
const fallback = failed.ProductThumbnail(props);
assert.equal(fallback.type, "div");
assert.equal(fallback.props.role, "img");
assert.equal(fallback.props["aria-label"], "Image unavailable for Oussama");
assert.equal(fallback.props.children, "O");

const changedUrl = failed.ProductThumbnail({ ...props, src: "https://example.invalid/replaced.jpg" });
assert.equal(changedUrl.type, "next-image", "a changed URL must be allowed to load");

const decorative = load().ProductThumbnail({ ...props, src: null, alt: "" });
assert.equal(decorative.type, "div");
assert.equal(decorative.props["aria-hidden"], true);

for (const [relativePath, requiredUsages] of [
  ["../src/components/header.tsx", 2],
  ["../src/app/cart/cart-view.tsx", 1],
  ["../src/app/admin/(protected)/products/product-form.tsx", 1],
]) {
  const consumer = readFileSync(new URL(relativePath, import.meta.url), "utf8");
  assert.match(consumer, /import ProductThumbnail from "@\/components\/product-thumbnail"/);
  assert.ok(
    (consumer.match(/<ProductThumbnail/g) ?? []).length >= requiredUsages,
    `${relativePath} must render the shared fallback thumbnail.`,
  );
}

console.log("Product thumbnail remote image fallback passed.");
