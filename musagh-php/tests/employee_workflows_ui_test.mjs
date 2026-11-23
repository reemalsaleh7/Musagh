// Database-free tests of the actual employee browser script. Run with node <this file>.
import assert from "node:assert/strict";
import { webcrypto } from "node:crypto";
import { readFileSync } from "node:fs";
import test from "node:test";
import vm from "node:vm";
const source = readFileSync(new URL("../public/assets/js/employee-workflows.js", import.meta.url), "utf8");
function element() {
  return { value: "0", hidden: false, disabled: false, checked: false, indeterminate: false, textContent: "", dataset: {}, children: [], events: {},
    classList: { add() {}, remove() {}, toggle() {} }, setAttribute() {}, closest() { return this.parent ||= element(); },
    addEventListener(name, handler) { this.events[name] = handler; },
    replaceChildren() { this.children = []; }, append(child) { this.children.push(child); }, focus() {}, select() {},
    querySelectorAll() { return []; }, querySelector() { return this.button ||= element(); } };
}
function page({ sales = false, forms = [], storage = new Map(), display = true } = {}) {
  const elements = new Map();
  const document = {
    events: {}, addEventListener(n, f) { this.events[n] = f; },
    querySelectorAll: () => forms,
    createElement: () => element(),
    getElementById(id) {
      if (id === "sale-scan" && !sales) return null;
      if (id === "sale-display-open" && !display) return null;
      if (!elements.has(id)) elements.set(id, element());
      return elements.get(id);
    },
  };
  if (sales) document.getElementById("sale-scan").elements = { code: element() };
  const errors = [];
  const context = vm.createContext({
    document, crypto: webcrypto, Uint8Array,
    // Timers of the page (discount pause, messages): real but never keep the test process alive; the approval
    // status check that repeats every few seconds is not run here
    setTimeout: (fn, ms) => { const t = setTimeout(fn, ms); t.unref(); return t; }, clearTimeout,
    setInterval: () => 0, clearInterval: () => {},
    FormData: class { constructor(form) { this.values = Object.entries(form.fields || {}); } [Symbol.iterator]() { return this.values[Symbol.iterator](); } },
    sessionStorage: { getItem: k => storage.get(k) ?? null, setItem: (k, v) => storage.set(k, v), removeItem: k => storage.delete(k) },
    window: { location: { pathname: sales ? "/sales.php" : "/support.php", href: "" } },
    getLanguage: () => "en", tx: (ar, en) => en,
    errorMessage: code => code, showToast: message => errors.push(message), postJson: async () => ({ ok: true, data: {} }),
  });
  vm.runInContext(source, context);
  return { context, elements, errors, storage };
}
const event = { preventDefault() {} };
// Adding an item goes through a queue and finishes after the submit handler returns: wait for it
const settle = async () => { for (let i = 0; i < 20; i++) await new Promise(resolve => setTimeout(resolve, 0)); };
const item = { id: 7, code: "MS-7", karat: 21, weight_mg: 1000 };
const quote = { lines: [{ item_id: 7, karat_rate_fils: 42000, gold_fils: 42000, making_fils: 2000, fees_fils: 500, discount_fils: 0, vat_fils: 250, total_fils: 44750 }],
  totals: { total_fils: 44750 }, quote_key: "quote-fixture", needs_approval: false, approval: null, rate_source: "Fixture", rate_updated_at: "2026-01-01" };
test("operation retry keys survive failure/reload and separate payloads", async () => {
  const storage = new Map(); const p = page({ storage });
  const data = { operation: "support_create", subject: "Issue", description: "Details" };
  const key = p.context.employeePending(data).key;
  assert.equal(page({ storage }).context.employeePending(data).key, key);
  assert.notEqual(p.context.employeePending({ ...data, description: "Changed" }).key, key);
});

test("sales initializes and checks out when customer display is disabled", async () => {
  const p = page({ sales: true, display: false });
  const calls = [];
  p.context.postJson = async (url, data) => {
    calls.push(data);
    return { ok: true, data: data.operation === "scan" ? { item } : data.operation === "quote" ? quote : { sale_id: 13 } };
  };
  p.elements.get("sale-scan").elements.code.value = item.code;
  await p.elements.get("sale-scan").events.submit(event); await settle();
  p.elements.get("sale-checkout").fields = { payment_method: "cash" };
  await p.elements.get("sale-checkout").events.submit(event);
  assert.equal(calls.filter(x => x.operation === "checkout").length, 1);
  assert.equal(p.context.window.location.href, "/invoice.php?id=13");
});

test("card checkout requires a payment reference before sending", async () => {
  const p = page({ sales: true, display: false });
  const calls = [];
  p.context.postJson = async (url, data) => {
    calls.push(data); return { ok: true, data: data.operation === "scan" ? { item } : quote };
  };
  p.elements.get("sale-scan").elements.code.value = item.code;
  await p.elements.get("sale-scan").events.submit(event); await settle();
  p.elements.get("sale-checkout").fields = { payment_method: "card", payment_reference: "" };
  await p.elements.get("sale-checkout").events.submit(event);
  assert.equal(calls.filter(x => x.operation === "checkout").length, 0);
  assert.equal(p.errors.at(-1), "PAYMENT_INVALID");
});
test("network retry reuses operation key; success clears it", async () => {
  const p = page(); const calls = [];
  p.context.postJson = async (url, data) => { calls.push(data); return calls.length === 1 ? { ok: false, data: { error: "NETWORK" } } : { ok: true, data: { ticket_id: 1 } }; };
  const data = { operation: "support_create", subject: "Issue" };
  await p.context.employeeCall(data, true); await p.context.employeeCall(data, true);
  assert.equal(calls[0].idempotency_key, calls[1].idempotency_key);
  assert.equal(p.storage.size, 0); assert.deepEqual(p.errors, ["NETWORK"]);
});
test("generic forms suppress double clicks and remain disabled after success", async () => {
  const form = element(); form.dataset.operation = "support_create"; form.fields = { subject: "Issue", description: "Details" };
  const p = page({ forms: [form] }); let resolve; let calls = 0;
  p.context.postJson = () => { calls++; return new Promise(done => { resolve = done; }); };
  const pending = form.events.submit(event); await form.events.submit(event); assert.equal(calls, 1);
  resolve({ ok: true, data: { ticket_id: 5 } }); await pending;
  assert.equal(form.querySelector().disabled, true); await form.events.submit(event); assert.equal(calls, 1);
  assert.equal(p.context.window.location.href, "/support.php?id=5&created=1");   // the server saved it
});
test("refund checkbox is an explicit boolean; failure permits safe retry", async () => {
  const form = element(); form.dataset.operation = "refund"; form.fields = { return_id: "2", condition: "good" };
  form.querySelectorAll = () => [{ name: "condition_confirmed", checked: true }];
  const p = page({ forms: [form] }); const calls = [];
  p.context.postJson = async (url, data) => { calls.push(data); return { ok: false, data: { error: "RETURN_NOT_APPROVED" } }; };
  await form.events.submit(event); await form.events.submit(event);
  assert.equal(calls[0].condition_confirmed, true); assert.equal(calls[0].idempotency_key, calls[1].idempotency_key);
  assert.equal(form.querySelector().disabled, false);
});
test("checkout without a valid quote cannot submit", async () => {
  const p = page({ sales: true }); let calls = 0; p.context.postJson = async () => { calls++; };
  await p.elements.get("sale-checkout").events.submit(event);
  assert.equal(calls, 0); assert.deepEqual(p.errors, ["QUOTE_REQUIRED"]);
});
test("barcode → quote → checkout sends server quote identity and retries safely", async () => {
  const p = page({ sales: true }); const calls = []; let checkouts = 0;
  p.context.postJson = async (url, data) => {
    calls.push(data);
    if (data.operation === "scan") return { ok: true, data: { item } };
    if (data.operation === "quote") return { ok: true, data: quote };
    if (data.operation === "checkout") return ++checkouts === 1 ? { ok: false, data: { error: "NETWORK" } } : { ok: true, data: { sale_id: 9 } };
  };
  const scan = p.elements.get("sale-scan"); scan.elements.code.value = "MS-7"; await scan.events.submit(event); await settle();
  assert.match(p.elements.get("sale-total").textContent, /44.750/);
  const checkout = p.elements.get("sale-checkout"); checkout.fields = { payment_method: "cash", payment_reference: "" };
  await checkout.events.submit(event); await checkout.events.submit(event);
  const saves = calls.filter(x => x.operation === "checkout");
  assert.equal(saves.length, 2); assert.equal(saves[0].quote_key, "quote-fixture");
  assert.equal(saves[0].idempotency_key, saves[1].idempotency_key); assert.deepEqual(Array.from(saves[0].item_ids), [7]);
  assert.equal(p.context.window.location.href, "/invoice.php?id=9"); assert.equal(checkout.querySelector().disabled, true);
});
test("changing discount invalidates the displayed quote", async () => {
  const p = page({ sales: true }); const calls = [];
  p.context.postJson = async (url, data) => { calls.push(data); return { ok: true, data: data.operation === "scan" ? { item } : quote }; };
  await p.elements.get("sale-scan").events.submit(event); await settle();
  p.elements.get("sale-discount").value = "5"; p.elements.get("sale-discount").events.input();
  await p.elements.get("sale-checkout").events.submit(event);
  assert.equal(calls.filter(x => x.operation === "checkout").length, 0); assert.equal(p.errors.at(-1), "QUOTE_REQUIRED");
});
test("manager approval request (one item's discount) refreshes the employee status without an approval interface", async () => {
  const p = page({ sales: true }); const calls = []; let requested = false;
  p.context.postJson = async (url, data) => {
    calls.push(data);
    if (data.operation === "scan") return { ok: true, data: { item } };
    if (data.operation === "discount_request") { requested = true; return { ok: true, data: { approval_id: 3, status: "pending" } }; }
    return { ok: true, data: { ...quote, needs_approval: true, lines: [{ ...quote.lines[0], discount_fils: 5000, needs_approval: true,
      line_key: "line-fixture", approval: requested ? { id: 3, status: "pending" } : null }] } };
  };
  await p.elements.get("sale-scan").events.submit(event); await settle();
  assert.equal(p.elements.get("sale-request-discount").hidden, false);
  await p.elements.get("sale-request-discount").events.click(); await settle();
  const sent = calls.find(x => x.operation === "discount_request");
  assert.equal(sent.line_key, "line-fixture"); assert.equal(sent.item_id, 7);
  assert.match(p.elements.get("sale-approval").textContent, /waiting for the manager/);
  assert.equal(p.elements.get("sale-approval").dataset.tone, "warning");
  // One message only: the saved request is shown (amber) on the approval line; no extra "sent" notice
  assert.match(p.elements.get("sale-approval").textContent, /Request sent/);
  assert.equal(p.elements.get("sale-feedback").textContent, "");
  assert.equal(p.elements.get("sale-request-discount").hidden, true);
});
test("unconfirmed checkout can be retried after page reload", async () => {
  const storage = new Map(); const p = page({ sales: true, storage });
  p.context.postJson = async (url, data) => ({ ok: true, data: data.operation === "scan" ? { item } : quote });
  await p.elements.get("sale-scan").events.submit(event); await settle();
  p.context.postJson = async () => ({ ok: false, data: { error: "NETWORK" } });
  p.elements.get("sale-checkout").fields = { payment_method: "cash" };
  await p.elements.get("sale-checkout").events.submit(event);
  const next = page({ sales: true, storage }); let sent;
  next.context.postJson = async (url, data) => { sent = data; return { ok: true, data: { sale_id: 10 } }; };
  assert.equal(next.elements.get("sale-retry").hidden, false); await next.elements.get("sale-retry").events.click();
  assert.equal(sent.quote_key, "quote-fixture"); assert.equal(next.context.window.location.href, "/invoice.php?id=10");
});
