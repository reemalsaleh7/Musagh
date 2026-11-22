/*
 * Subscriptions overview (admin-renewals.php).
 * - Metrics count up briefly on the first load (skipped with "reduce motion"); the final value is in the HTML already.
 * - Instant filters: selects apply at once, the search after 300 ms; only the table is replaced (?partial=rows).
 *   Each change pushes the URL (so the browser's Back returns to the previous filters; popstate reloads the table).
 *   Older answers never replace newer ones (sequence number + AbortController). The CSV link follows the filters.
 */
(function () {
  /* ---------- Count-up ---------- */
  const reduce = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  if (!reduce && window.requestAnimationFrame) {
    document.querySelectorAll(".subs-metric [data-count]").forEach(function (el) {
      const target = Number(el.dataset.count) || 0;
      if (target === 0) return;
      const money = el.dataset.money === "1";
      const format = v => money ? (v / 1000).toFixed(3).replace(/\B(?=(\d{3})+(?!\d))/g, ",") : String(Math.round(v));
      const final = el.textContent;
      const start = performance.now(), duration = 650;
      el.textContent = format(0);
      requestAnimationFrame(function step(now) {
        const t = Math.min(1, (now - start) / duration);
        const eased = 1 - Math.pow(1 - t, 3);
        el.textContent = t < 1 ? format(money ? Math.round(target * eased) : target * eased) : final;
        if (t < 1) requestAnimationFrame(step);
      });
    });
  }

  /* ---------- Instant filters ---------- */
  const form = document.getElementById("subs-filters");
  const results = document.getElementById("subs-results");
  if (!form || !results || !window.fetch) return;
  const countBox = document.getElementById("subs-count");
  const errorBox = document.getElementById("subs-error");
  const exportLink = document.getElementById("subs-export");
  const resetLink = document.querySelector("[data-action=reset-filters]");
  const search = form.elements.q;
  const SELECTS = ["plan", "status", "payment", "expiry", "sort"];
  form.classList.add("is-live");
  let sequence = 0, controller = null, timer = null;

  function params(page) {
    const p = new URLSearchParams();
    if (search.value.trim() !== "") p.set("q", search.value.trim());
    ["plan", "status", "payment", "expiry"].forEach(n => { if (form.elements[n].value !== "") p.set(n, form.elements[n].value); });
    const [sort, direction] = form.elements.sort.value.split("-");
    if (sort !== "covered_until") p.set("sort", sort);
    if (direction === "desc") p.set("direction", "desc");
    if (page > 1) p.set("page", String(page));
    return p;
  }
  function fillFrom(query) {
    const p = new URLSearchParams(query);
    search.value = p.get("q") || "";
    ["plan", "status", "payment", "expiry"].forEach(n => { form.elements[n].value = p.get(n) || ""; });
    const wanted = (p.get("sort") || "covered_until") + "-" + (p.get("direction") === "desc" ? "desc" : "asc");
    form.elements.sort.value = Array.from(form.elements.sort.options).some(o => o.value === wanted) ? wanted : "covered_until-asc";
  }
  async function load(p, push) {
    const query = p.toString();
    if (push) history.pushState({ subs: true }, "", "/admin-renewals.php" + (query ? "?" + query : ""));
    const mine = ++sequence;
    if (controller) controller.abort();
    controller = new AbortController();
    results.classList.add("is-loading"); results.setAttribute("aria-busy", "true");
    errorBox.hidden = true;
    try {
      const q = new URLSearchParams(p); q.set("partial", "rows");
      const response = await fetch("/admin-renewals.php?" + q.toString(), { credentials: "same-origin", headers: { Accept: "application/json" }, signal: controller.signal });
      if (!response.ok) throw new Error("HTTP " + response.status);
      const data = await response.json();
      if (mine !== sequence) return;   // a newer request was sent
      results.innerHTML = data.html;
      countBox.innerHTML = data.count;
      exportLink.href = data.export;
      if (resetLink) resetLink.hidden = !data.filtered;
    } catch (error) {
      if (error.name === "AbortError" || mine !== sequence) return;
      errorBox.hidden = false;
    } finally {
      if (mine === sequence) { results.classList.remove("is-loading"); results.removeAttribute("aria-busy"); }
    }
  }
  SELECTS.forEach(n => form.elements[n].addEventListener("change", () => load(params(1), true)));
  search.addEventListener("input", () => { clearTimeout(timer); timer = setTimeout(() => load(params(1), true), 300); });
  form.addEventListener("submit", event => { event.preventDefault(); clearTimeout(timer); load(params(1), true); });
  if (resetLink) resetLink.addEventListener("click", event => {
    event.preventDefault(); clearTimeout(timer);
    fillFrom("");
    load(params(1), true);
    search.focus();
  });
  results.addEventListener("click", event => {
    const link = event.target.closest("a[data-page]");
    if (!link) return;
    event.preventDefault();
    load(params(parseInt(link.dataset.page, 10) || 1), true).then(() => document.getElementById("subs").scrollIntoView({ block: "start" }));
  });
  window.addEventListener("popstate", () => {
    fillFrom(window.location.search);
    const p = new URLSearchParams(window.location.search);
    load(p, false);
  });
})();
