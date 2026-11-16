/*
 * Reports pages: the "Print" button opens the browser's print dialog (print or save as PDF).
 * The print layout hides the menu, filters and buttons (main.css, @media print).
 * Folded tables ("Show the numbers") are opened before printing so the paper copy has every number.
 */

document.querySelectorAll("[data-action='print-report']").forEach(function (button) {
  button.addEventListener("click", function () {
    window.print();
  });
});

window.addEventListener("beforeprint", function () {
  document.querySelectorAll("details.report-details").forEach(function (details) {
    details.open = true;
  });
});
