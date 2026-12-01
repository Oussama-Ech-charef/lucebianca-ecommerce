import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/app/shop/product-card.tsx", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, {
  compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX },
}).outputText;

function render(imageFailed) {
  let nextImageFailed = imageFailed;
  const module = { exports: {} };
  const jsx = (type, props) => ({ type, props });
  vm.runInNewContext(compiled, {
    module,
    exports: module.exports,
    require(name) {
      if (name === "react") {
        return { useState: (initial) => [nextImageFailed, (value) => { nextImageFailed = value; }] };
      }
      if (name === "react/jsx-runtime") return { jsx, jsxs: jsx };
      if (name === "next/image") return { default: "next-image" };
      if (name === "next/link") return { default: "next-link" };
      if (name === "@/lib/storefront") return { formatPrice: (value) => `${value} MAD` };
      throw new Error(`Unexpected dependency: ${name}`);
    },
  });
  return { render: module.exports.default, imageFailed: () => nextImageFailed };
}

function product() {
  return {
    id: 1,
    slug: "remote-image",
    name: "Remote image garment",
    base_price: "300.00",
    sale_price: null,
    images: [{ image_url: "https://example.invalid/missing.jpg", is_main: 1 }],
  };
}

function mediaChild(tree) {
  return tree.props.children[0].props.children[0];
}

const initial = render(false);
const image = mediaChild(initial.render({ product: product() }));
assert.equal(image.type, "next-image");
assert.equal(typeof image.props.onError, "function");
image.props.onError();
assert.equal(initial.imageFailed(), true, "an image error must persist a failed-image state");

const failed = render(true);
const fallback = mediaChild(failed.render({ product: product() }));
assert.equal(fallback.type, "div");
assert.equal(fallback.props.role, "img");
assert.equal(fallback.props["aria-label"], "Image unavailable for Remote image garment");
assert.equal(fallback.props.children, "R");

const absent = render(false);
const withoutImage = mediaChild(absent.render({ product: { ...product(), images: [] } }));
assert.equal(withoutImage.type, "div");
assert.equal(withoutImage.props["aria-label"], "Image unavailable for Remote image garment");

console.log("Product-card remote image failure fallback passed.");
