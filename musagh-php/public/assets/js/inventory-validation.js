/* Browser feedback only: inventory.php always repeats validation before writing. */
function validateInventoryValues(values, hiddenCost = false) {
  const errors = {};
  const text = field => typeof values[field] === "string" ? values[field].trim() : "";
  const amount = value => /^\d{1,9}(\.\d{1,3})?$/.test(value);
  if (!text("type") || text("type") === "__add_type__") errors.type = "required";
  if (!/^(18|21|22|24)[kK]?$/.test(text("karat"))) errors.karat = "invalid_choice";
  if (!/^\d{1,5}(\.\d{1,3})?$/.test(text("weight_g")) || Number(text("weight_g")) <= 0 || Number(text("weight_g")) > 5000) errors.weight_g = "invalid_weight";
  if (!hiddenCost && !amount(text("cost_bhd"))) errors.cost_bhd = text("cost_bhd") ? "invalid_amount" : "required";
  ["description_ar", "description_en", "supplier"].forEach(field => {
    if (Array.from(text(field)).length > 200) errors[field] = "too_long";
  });
  const basis = text("making_basis");
  if (basis && !["per_gram", "per_item", "percent_gold"].includes(basis)) errors.making_basis = "invalid_choice";
  const making = text("making_value");
  if (making && (basis === "percent_gold" ? !/^\d{1,3}(\.\d{1,2})?$/.test(making) || Number(making) > 100 : !amount(making))) errors.making_value = "invalid_amount";
  if (text("fees_bhd") && !amount(text("fees_bhd"))) errors.fees_bhd = "invalid_amount";
  return errors;
}
