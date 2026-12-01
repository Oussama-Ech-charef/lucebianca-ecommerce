import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/lib/pagination.ts", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2020 } }).outputText;
const module = { exports: {} };
vm.runInNewContext(compiled, { module, exports: module.exports });
const windowFor = (...args) => Array.from(module.exports.paginationWindow(...args));
assert.deepEqual(windowFor(1, 0), []);
assert.deepEqual(windowFor(1, 1), [1]);
assert.deepEqual(windowFor(2, 4), [1, 2, 3, 4]);
assert.deepEqual(windowFor(1, 1000), [1, 2, "ellipsis", 1000]);
assert.deepEqual(windowFor(500, 1000), [1, "ellipsis", 499, 500, 501, "ellipsis", 1000]);
assert.deepEqual(windowFor(1000, 1000), [1, "ellipsis", 999, 1000]);
assert.deepEqual(windowFor(3, 5), [1, 2, 3, 4, 5]);
assert.ok(windowFor(500_000, 1_000_000).length <= 7);
console.log("Bounded pagination windows passed first, middle, last and large-catalog cases.");
