import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/lib/size-guide.ts", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS } }).outputText;
const module = { exports: {} };
vm.runInNewContext(compiled, { module, exports: module.exports });
const { readSizeGuide } = module.exports;
const row = { size: "M", chest: "52.5", length: "71", shoulder: "48", sleeve: "23" };
assert.equal(readSizeGuide(JSON.stringify([row]))[0].chest, "52.5");
for (const value of [undefined, "{}", "[", JSON.stringify([row, row]), JSON.stringify([{ ...row, chest: "0" }]), JSON.stringify([{ ...row, chest: "301" }])]) {
  assert.equal(readSizeGuide(value).length, 0);
}
console.log("Owner size measurements render only when valid; missing or invalid data stays unavailable.");
