/*
 * Manager dashboard: choosing a branch shows its numbers straight away.
 * Without JavaScript the "Show" button submits the same form.
 */

const dashboardFilter = document.getElementById("dashboard-filter");

if (dashboardFilter) {
  document.getElementById("dashboard-filter-submit").hidden = true;
  document.getElementById("dashboard-branch").addEventListener("change", function () {
    dashboardFilter.submit();
  });
}
