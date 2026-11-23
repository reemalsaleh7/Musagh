/*
 * Edit item page: sends the form to the server, which checks and saves it.
 * - Field errors appear under the matching input.
 * - An unusual purchase cost (compared with today's gold value) asks for confirmation first.
 * - The Save button is disabled while saving, so a double click cannot save twice.
 */

const editForm = document.getElementById("item-edit-form");

async function sendItemChanges(confirmCostWarning) {
  return postJson("/api/inventory/update-item.php", {
    item_id: editForm.dataset.itemId,
    values: readForm(editForm),
    confirm_cost_warnings: confirmCostWarning,
  });
}

editForm.addEventListener("submit", async function (event) {
  event.preventDefault();
  const button = editForm.querySelector("[type='submit']");
  if (button.disabled) return;
  button.disabled = true;
  clearFieldErrors(editForm);
  const errors = validateInventoryValues(readForm(editForm), !editForm.elements.cost_bhd);
  if (Object.keys(errors).length) {
    showFieldErrors(editForm, errors);
    showToast(errorMessage("VALIDATION"), "error");
    button.disabled = false;
    return;
  }

  let result = await sendItemChanges(false);
  if (result.data.error === "COST_NEEDS_CONFIRMATION") {
    const warning = result.data.warning;
    const message = t(warning.cost_bhd === "cost_low" ? "warn.cost_low" : "warn.cost_high", { value: warning.gold_value_bhd })
      + "\n\n" + tx("هل تريد الحفظ كما هي؟", "Save it as entered?");
    if (!window.confirm(message)) {
      button.disabled = false;
      return;
    }
    result = await sendItemChanges(true);
  }

  if (result.ok) {
    // Stay disabled: the page is moving back to the item
    window.location.href = "/item.php?id=" + editForm.dataset.itemId;
    return;
  }
  button.disabled = false;
  if (result.data.fields) showFieldErrors(editForm, result.data.fields);
  showToast(errorMessage(result.data.error), "error", "item-edit");
});
