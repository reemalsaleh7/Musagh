/*
 * Manager dashboard: choosing a period or branch shows its numbers straight away.
 * A custom range waits for both dates and the "Show" button.
 * Without JavaScript the "Show" button submits the same form (the date fields are then always shown).
 */

const dashboardFilter = document.getElementById("dashboard-filter");

if (dashboardFilter) {
  const submitButton = document.getElementById("dashboard-filter-submit");
  const periodSelect = document.getElementById("dashboard-period");
  const dates = document.getElementById("dashboard-dates");
  const branchSelect = document.getElementById("dashboard-branch");

  function isCustom() {
    return periodSelect !== null && periodSelect.value === "custom";
  }

  function updateCustomFields() {
    if (dates) dates.hidden = !isCustom();
    submitButton.hidden = !isCustom();
  }

  updateCustomFields();

  if (periodSelect) {
    periodSelect.addEventListener("change", function () {
      updateCustomFields();
      if (!isCustom()) dashboardFilter.submit();
    });
  }
  if (branchSelect) {
    branchSelect.addEventListener("change", function () {
      if (!isCustom()) dashboardFilter.submit();
    });
  }
}
