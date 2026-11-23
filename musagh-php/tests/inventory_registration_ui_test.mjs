// Database-free tests of the actual shared Quick Entry / Import save script.
// Run: node musagh-php/tests/inventory_registration_ui_test.mjs
import assert from "node:assert/strict";
import { webcrypto } from "node:crypto";
import { readFileSync } from "node:fs";
import test from "node:test";
import vm from "node:vm";

const script = readFileSync(new URL("../public/assets/js/items-review.js", import.meta.url), "utf8");
const rows = [{ type: "ring", karat: "21", weight_g: "3", cost_bhd: "100" }];
const success = () => ({ ok: true, status: 200, data: { items: [{ id: 42, code: "MS-42" }] } });

function page(storage = new Map(), pathname = "/inventory-new.php") {
  const elements = new Map();
  const document = {
    addEventListener() {},
    getElementById(id) {
      if (!elements.has(id)) {
        elements.set(id, {
          dataset: { config: JSON.stringify({ karats: [24, 22, 21, 18], bases: {}, max_rows: 200 }) },
          querySelectorAll: () => [],
          addEventListener() {},
        });
      }
      return elements.get(id);
    },
  };
  const context = vm.createContext({
    document,
    crypto: webcrypto,
    Uint8Array,
    sessionStorage: {
      getItem: key => storage.get(key) ?? null,
      setItem: (key, value) => storage.set(key, value),
      removeItem: key => storage.delete(key),
    },
    window: { location: { pathname, href: "" }, confirm: () => true },
    tx: (ar, en) => en,
    t: key => key,
    showToast() {},
    errorMessage: code => code,
  });
  vm.runInContext(readFileSync(new URL('../public/assets/js/inventory-validation.js', import.meta.url), 'utf8'), context);
  vm.runInContext(script, context);
  context.getReviewRows = () => structuredClone(rows);
  context.showRowMessages = () => 0;
  return context;
}

test("identical payload retains a key; changed item data gets a new key", () => {
  const p = page();
  const key = p.registrationKeyFor(rows);
  assert.match(key, /^[0-9a-f]{32}$/);
  assert.equal(p.registrationKeyFor(structuredClone(rows)), key);
  assert.notEqual(p.registrationKeyFor([{ ...rows[0], weight_g: "4" }]), key);
});

test("pending key survives a reload in the same tab", () => {
  const storage = new Map();
  const key = page(storage).registrationKeyFor(rows);
  assert.equal(page(storage).registrationKeyFor(rows), key);
});

for (const pathname of ["/inventory-new.php", "/inventory-import.php"]) {
  test(`${pathname}: network failure retry reuses key, success clears it and opens labels`, async () => {
    const storage = new Map();
    const p = page(storage, pathname);
    const calls = [];
    p.postJson = async (url, body) => {
      calls.push({ url, body });
      return calls.length === 1 ? { ok: false, status: 0, data: { error: "NETWORK" } } : success();
    };
    await p.saveReviewRows();
    assert.equal(storage.size, 1);
    assert.equal(p.document.getElementById("review-save").disabled, false);
    await p.saveReviewRows();
    assert.equal(calls[0].body.idempotency_key, calls[1].body.idempotency_key);
    assert.equal(calls[0].url, "/api/inventory/register-items.php");
    assert.equal(storage.size, 0);
    assert.equal(p.window.location.href, "/labels.php?new=1&ids=42");
    assert.notEqual(p.registrationKeyFor(rows), calls[0].body.idempotency_key);
  });
}

test("double click sends one in-flight registration", async () => {
  const p = page();
  let resolve;
  let calls = 0;
  p.postJson = () => {
    calls++;
    return new Promise(done => { resolve = done; });
  };
  const first = p.saveReviewRows();
  await p.saveReviewRows();
  assert.equal(calls, 1);
  resolve(success());
  await first;
});

test("cost-warning confirmation sends the original key and row payload", async () => {
  const p = page();
  const calls = [];
  p.postJson = async (url, body) => {
    calls.push(body);
    return calls.length === 1
      ? { ok: false, status: 409, data: { error: "COST_NEEDS_CONFIRMATION", row_warnings: {} } }
      : success();
  };
  await p.saveReviewRows();
  assert.equal(calls.length, 2);
  assert.equal(calls[0].idempotency_key, calls[1].idempotency_key);
  assert.equal(calls[1].confirm_cost_warnings, true);
  assert.equal(JSON.stringify(calls[0].rows), JSON.stringify(calls[1].rows));
});

test("canceling a cost warning keeps the pending key and re-enables saving", async () => {
  const p = page();
  p.window.confirm = () => false;
  let key;
  p.postJson = async (url, body) => {
    key = body.idempotency_key;
    return { ok: false, status: 409, data: { error: "COST_NEEDS_CONFIRMATION", row_warnings: {} } };
  };
  await p.saveReviewRows();
  assert.equal(p.registrationKeyFor(rows), key);
  assert.equal(p.document.getElementById("review-save").disabled, false);
});

test("unavailable session storage still retains the key for in-page retries", () => {
  const p = page();
  p.sessionStorage.setItem = () => { throw new Error("storage blocked"); };
  const key = p.registrationKeyFor(rows);
  assert.equal(p.registrationKeyFor(rows), key);
});
