import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/app/product/[slug]/gallery.tsx", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, {
  compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX },
}).outputText;

function load(failedImageIds) {
  let state = failedImageIds;
  const module = { exports: {} };
  const jsx = (type, props) => ({ type, props });
  vm.runInNewContext(compiled, {
    module,
    exports: module.exports,
    require(name) {
      if (name === "react") return {
        useState: () => [state, (update) => { state = typeof update === "function" ? update(state) : update; }],
      };
      if (name === "react/jsx-runtime") return { jsx, jsxs: jsx };
      if (name === "next/image") return { default: "next-image" };
      if (name === "swiper/react") return { Swiper: "swiper", SwiperSlide: "swiper-slide" };
      if (name === "swiper/modules") return { Navigation: "navigation", Pagination: "pagination" };
      if (name.startsWith("swiper/css")) return {};
      throw new Error(`Unexpected dependency: ${name}`);
    },
  });
  return { Gallery: module.exports.default, state: () => state };
}

const image = { id: 41, image_url: "https://example.invalid/missing.jpg", is_main: 1, sort_order: 0 };
const initial = load(new Set());
const initialTree = initial.Gallery({ images: [image] });
const imageComponent = initialTree.props.children;
const imageElement = imageComponent.type(imageComponent.props);
assert.equal(imageElement.type, "next-image");
assert.equal(typeof imageElement.props.onError, "function");
imageElement.props.onError();
assert.equal(initial.state().has(41), true, "the failed gallery image must be remembered by id");

const failed = load(new Set([41]));
const failedTree = failed.Gallery({ images: [image] });
const fallbackComponent = failedTree.props.children;
const fallback = fallbackComponent.type(fallbackComponent.props);
assert.equal(fallback.type, "div");
assert.equal(fallback.props.role, "img");
assert.equal(fallback.props["aria-label"], "Product image unavailable");
assert.equal(fallback.props.children, "Luce Bianca");

console.log("Gallery remote image failure fallback passed.");
