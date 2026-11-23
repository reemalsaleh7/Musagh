/*
 * Quick entry: "Create rows" adds N rows to the review table, each pre-filled with the shared details.
 * The employee then types each item's weight and cost, and changes anything that differs.
 */

const sharedForm = document.getElementById("shared-details-form");

sharedForm.addEventListener("submit", function (event) {
  event.preventDefault();
  const shared = readForm(sharedForm);
  const count = Number(shared.count);
  if (!/^\d+$/.test(shared.count) || count < 1 || count > 50
      || document.querySelectorAll("#review-rows tr.item-row").length + count > 200) {
    showToast(errorMessage("TOO_MANY_ROWS"), "error");
    return;
  }
  delete shared.count;
  if (shared.type === ADD_TYPE_VALUE) shared.type = "";   // "+ Add type" is a choice, not a type

  for (let i = 0; i < count; i++) {
    addReviewRow(shared);
  }
  // Move to the weight of the first new row so typing can start straight away
  const rows = document.querySelectorAll("#review-rows tr.item-row");
  const firstNewRow = rows[Math.max(0, rows.length - count)];
  if (firstNewRow) firstNewRow.querySelector("[name='weight_g']").focus();
});
