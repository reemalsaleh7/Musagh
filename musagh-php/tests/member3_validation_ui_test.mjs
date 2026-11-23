import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import vm from "node:vm";
const context = vm.createContext({});
vm.runInContext(readFileSync(new URL("../public/assets/js/inventory-validation.js", import.meta.url), "utf8"), context);
const valid = { type: "ring", karat: "21", weight_g: "1.250", cost_bhd: "40.000" };
test("valid item and zero purchase cost preserve existing rules", () => {
  assert.equal(Object.keys(context.validateInventoryValues(valid)).length, 0);
  assert.equal(Object.keys(context.validateInventoryValues({ ...valid, cost_bhd: "0" })).length, 0);
});
for (const [field, value] of [["karat", "21KK"], ["karat", "14"], ["weight_g", "0"], ["weight_g", "-1"],
  ["weight_g", "5000.001"], ["weight_g", "1.0001"], ["cost_bhd", "1.0001"], ["cost_bhd", "-1"],
  ["supplier", "x".repeat(201)], ["fees_bhd", "."], ["making_basis", "unknown"]]) {
  test(`rejects invalid ${field}: ${String(value).slice(0, 20)}`, () => assert.ok(context.validateInventoryValues({ ...valid, [field]: value })[field]));
}
test("percent making charge enforces precision and upper bound", () => {
  assert.ok(context.validateInventoryValues({ ...valid, making_basis: "percent_gold", making_value: "100.01" }).making_value);
  assert.ok(context.validateInventoryValues({ ...valid, making_basis: "percent_gold", making_value: "1.001" }).making_value);
});
test("branch edit validates without revealing or submitting purchase cost", () => {
  const { cost_bhd, ...edit } = valid;
  assert.equal(Object.keys(context.validateInventoryValues(edit, true)).length, 0);
});
