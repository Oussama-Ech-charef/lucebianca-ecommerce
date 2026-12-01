import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/lib/config.ts", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS } }).outputText;
function load(environment) {
  const module = { exports: {} };
  const warnings = [];
  vm.runInNewContext(compiled, {
    module, exports: module.exports, URL,
    process: { env: environment },
    console: { warn: (message) => warnings.push(message) },
  });
  return { config: module.exports, warnings };
}

const development = load({ NODE_ENV: "development" });
assert.equal(development.config.API_URL, "http://localhost:8090");
development.config.warnIfPlaceholderConfig();
assert.equal(development.warnings.length, 0);

const invalidProduction = load({ NODE_ENV: "production", NEXT_PUBLIC_SITE_URL: "https://shop.example.test", NEXT_PUBLIC_API_URL: "http://localhost:8090" });
for (const bad of ["not a URL", "http://example.test", "https://localhost", "https://shop.localhost", "https://127.0.0.1", "https://[::1]", "https://user:password@example.test"]) {
  assert.equal(invalidProduction.config.isProductionSite(bad), false, bad);
}
assert.equal(invalidProduction.config.isProductionSite("https://api.example.test"), true);
assert.throws(() => invalidProduction.config.warnIfPlaceholderConfig(), /NEXT_PUBLIC_API_URL/);
assert.throws(() => invalidProduction.config.warnIfPlaceholderConfig(), /NEXT_PUBLIC_API_URL/);
assert.equal(invalidProduction.warnings.length, 0);

const validProduction = load({ NODE_ENV: "production", NEXT_PUBLIC_SITE_URL: "https://shop.example.test", NEXT_PUBLIC_API_URL: "https://api.example.test" });
validProduction.config.warnIfPlaceholderConfig();
validProduction.config.warnIfPlaceholderConfig();
assert.equal(validProduction.warnings.length, 1);
assert.match(validProduction.warnings[0], /SOCIAL_LINKS/);
assert.doesNotMatch(validProduction.warnings[0], /password/);
console.log("Production configuration gate and development defaults passed.");
