import assert from "node:assert/strict";
import { webcrypto } from "node:crypto";
import { readFileSync } from "node:fs";
import test from "node:test";
import vm from "node:vm";

function page(file = { size: 3, type: "image/png", arrayBuffer: async () => new Uint8Array([1, 2, 3]).buffer }) {
  const button = { disabled: false };
  const form = { dataset: { ticketId: "7" }, elements: { screenshot: { files: [file] } },
    querySelector: () => button, addEventListener(name, fn) { this[name] = fn; } };
  const storage = new Map(); const errors = []; const calls = []; let reloads = 0;
  const context = vm.createContext({
    document: { getElementById: id => id === "support-screenshot-form" ? form : null, querySelectorAll: () => [] },
    crypto: webcrypto, Uint8Array,
    FormData: class { constructor() { this.values = new Map(); } append(k, v) { this.values.set(k, v); } get(k) { return this.values.get(k); } },
    window: { location: { pathname: "/support.php", reload() { reloads++; } } },
    sessionStorage: { getItem: k => storage.get(k) ?? null, setItem: (k, v) => storage.set(k, v), removeItem: k => storage.delete(k) },
    postJson: async () => ({}), postFormData: async (url, body) => { calls.push(body); return { ok: true }; },
    tx: (a, e) => e, errorMessage: code => code, showToast: message => errors.push(message),
  });
  vm.runInContext(readFileSync(new URL("../public/assets/js/employee-workflows.js", import.meta.url), "utf8"), context);
  vm.runInContext(readFileSync(new URL("../public/assets/js/support-attachments.js", import.meta.url), "utf8"), context);
  return { context, form, button, calls, errors, storage, reloads: () => reloads };
}
const event = { preventDefault() {} };
test("screenshot uploads with a durable key and clears it after success", async () => {
  const p = page(); await p.form.submit(event);
  assert.match(p.calls[0].get("idempotency_key"), /^[0-9a-f]{32}$/);
  assert.equal(p.calls[0].get("ticket_id"), "7");
  assert.equal(p.storage.size, 0); assert.equal(p.reloads(), 1);
});
test("screenshot network retry reuses the same key and re-enables the button", async () => {
  const p = page(); const keys = [];
  p.context.postFormData = async (url, body) => { keys.push(body.get("idempotency_key")); return { ok: false, data: { error: "NETWORK" } }; };
  await p.form.submit(event); await p.form.submit(event);
  assert.equal(keys.length, 2); assert.equal(keys[0], keys[1]); assert.equal(p.button.disabled, false);
});
test("screenshot double click sends once while digest is pending", async () => {
  let release;
  const p = page({ size: 3, type: "image/png", arrayBuffer: () => new Promise(done => { release = done; }) });
  const pending = p.form.submit(event); await p.form.submit(event);
  release(new Uint8Array([1, 2, 3]).buffer); await pending;
  assert.equal(p.calls.length, 1);
});
test("oversized screenshot is rejected before upload", async () => {
  const p = page({ size: 3 * 1024 * 1024 + 1, type: "image/png" }); await p.form.submit(event);
  assert.equal(p.calls.length, 0); assert.equal(p.errors[0], "FILE_TOO_LARGE");
});
test("unsupported screenshot type is rejected before upload", async () => {
  const p = page({ size: 100, type: "image/svg+xml" }); await p.form.submit(event);
  assert.equal(p.calls.length, 0); assert.equal(p.errors[0], "FILE_TYPE");
});
