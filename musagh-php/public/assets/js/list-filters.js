/*
 * Immediate list filters (shared): a <form data-auto-filter method="get"> submits itself when a select changes, and
 * after a short pause in a search box (debounced). The filters stay in the address, so they are kept on reload,
 * on Back, and in shared links. Enter in the search box submits at once.
 * Period filters: <select data-period> with a "custom" option; the [data-custom-dates] fields show only for a custom
 * range, which waits for both dates and the [data-filter-submit] button. Without JavaScript the button and the date
 * fields are always there, so the form still works.
 */
(() => {
  const DELAY_MS = 450;
  document.querySelectorAll("form[data-auto-filter]").forEach(form => {
    let timer = null;
    const period = form.querySelector("select[data-period]");
    const dates = form.querySelector("[data-custom-dates]");
    const button = form.querySelector("[data-filter-submit]");
    const isCustom = () => period !== null && period.value === "custom";
    const sync = () => {
      if (dates) dates.hidden = !isCustom();
      if (button) button.hidden = !isCustom();
    };
    const submit = () => {
      clearTimeout(timer);
      if (isCustom()) {
        const inputs = dates ? Array.from(dates.querySelectorAll("input")) : [];
        if (inputs.some(input => input.value === "")) return;   // A custom range waits for both dates
      }
      form.requestSubmit ? form.requestSubmit() : form.submit();
    };
    sync();
    form.querySelectorAll("select").forEach(select => select.addEventListener("change", () => {
      if (select === period) {
        sync();
        if (isCustom()) { const first = dates && dates.querySelector("input"); if (first) first.focus(); return; }
      }
      submit();
    }));
    form.querySelectorAll("input[type=search]").forEach(input => {
      input.addEventListener("input", () => { clearTimeout(timer); timer = setTimeout(submit, DELAY_MS); });
    });
    // Keep the cursor in the field that changed after the page reloads with the new results
    let focused = null;
    try { focused = sessionStorage.getItem("musagh-filter-focus"); sessionStorage.removeItem("musagh-filter-focus"); } catch {}
    if (focused) {
      const input = form.querySelector("#" + CSS.escape(focused));
      if (input) {
        input.focus();
        if (input.type === "search") { const end = input.value.length; try { input.setSelectionRange(end, end); } catch {} }
      }
    }
    form.addEventListener("submit", () => {
      const active = document.activeElement;
      if (active && form.contains(active) && active.id) {
        try { sessionStorage.setItem("musagh-filter-focus", active.id); } catch {}
      }
    });
  });
})();
