/*
 * Reports page: the "Print" button opens the browser's print dialog (print or save as PDF).
 * The print layout hides the menu, filters and buttons (main.css, @media print).
 */

document.querySelectorAll("[data-action='print-report']").forEach(function (button) {
  button.addEventListener("click", function () {
    window.print();
  });
});
