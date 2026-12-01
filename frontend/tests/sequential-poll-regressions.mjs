import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";
import ts from "typescript";

const source = readFileSync(new URL("../src/lib/sequential-poll.ts", import.meta.url), "utf8");
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS } }).outputText;
const timers = new Map();
const delays = [];
let timerId = 0;
const module = { exports: {} };
vm.runInNewContext(compiled, {
  module, exports: module.exports, AbortController,
  setTimeout(fn, delay) { const id = ++timerId; timers.set(id, fn); delays.push(delay); return id; },
  clearTimeout(id) { timers.delete(id); },
});
const poll = module.exports.sequentialPoll;
const flush = async () => { for (let i = 0; i < 5; i++) await Promise.resolve(); };
function tick() {
  const entry = timers.entries().next().value;
  assert.ok(entry, "expected a scheduled attempt");
  timers.delete(entry[0]);
  entry[1]();
}

let resolveRequest;
let signal;
let attempts = 0;
let published = 0;
const stop = poll({
  request: (currentSignal) => { signal = currentSignal; return new Promise((resolve) => { resolveRequest = resolve; }); },
  onAttempt: () => { attempts++; },
  onResult: () => { published++; return false; },
  onError: () => false,
  onExhausted: () => { throw new Error("Unexpected exhaustion"); },
  maxAttempts: 3, delayMs: 3,
});
tick();
assert.equal(attempts, 1);
assert.equal(timers.size, 0, "a slow request must not schedule another request");
resolveRequest("pending");
await flush();
assert.equal(published, 1);
assert.equal(timers.size, 1);
tick();
assert.equal(attempts, 2);
stop();
assert.equal(signal.aborted, true);
resolveRequest("late paid");
await flush();
assert.equal(published, 1, "stopped requests must not publish late results");
assert.equal(timers.size, 0);

let errors = 0;
let exhausted = 0;
poll({
  request: async () => { throw new Error("synthetic network failure"); },
  onAttempt: () => {}, onResult: () => false,
  onError: () => { errors++; return false; },
  onExhausted: () => { exhausted++; }, maxAttempts: 3, delayMs: 3,
});
for (let i = 0; i < 3; i++) { tick(); await flush(); }
assert.equal(errors, 3);
assert.equal(exhausted, 1);
assert.equal(timers.size, 0);

let delayedAttempts = 0;
poll({
  request: async () => { delayedAttempts++; throw new Error("rate limited"); },
  onAttempt: () => {}, onResult: () => false, onError: () => false,
  retryDelayMs: () => 20_000,
  onExhausted: () => {}, maxAttempts: 2, delayMs: 3000,
});
tick();
await flush();
assert.equal(delays.at(-1), 20_000, "Retry-After must delay the next attempt");
tick();
await flush();
assert.equal(delayedAttempts, 2);
assert.equal(timers.size, 0, "Retry-After must not bypass the attempt limit");

let terminal = 0;
poll({
  request: async () => "paid", onAttempt: () => {},
  onResult: () => { terminal++; return true; }, onError: () => false,
  onExhausted: () => { throw new Error("Unexpected exhaustion"); }, maxAttempts: 3, delayMs: 3,
});
tick();
await flush();
assert.equal(terminal, 1);
assert.equal(timers.size, 0);
console.log("Sequential payment polling: slow, cancelled, failed and terminal cases passed.");
