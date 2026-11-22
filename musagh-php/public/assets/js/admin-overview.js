/*
 * Platform admin overview (admin.php), admin only.
 *   1. KPI numbers count up from 0 once per page load (about 600 ms). Zero stays zero. The visible number is
 *      aria-hidden; screen readers read the final value once from the hidden copy next to it.
 *   2. Instant table filters: selects apply at once, search after 300 ms. Only the table, the count and the pages
 *      are replaced (admin.php?partial=shops). The URL keeps the filters (back from "details" returns to them),
 *      a newer request always wins over an older one, and a failure shows a clear message.
 *   3. Summary charts: horizontal bars (default), columns or doughnut, same data and colours; the choice is
 *      remembered in this browser only.
 * prefers-reduced-motion: no counting and no chart animation (values appear at once).
 */
(function () {
  "use strict";
  const reduceMotion = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  const DURATION = 600;
  const ease = t => 1 - Math.pow(1 - t, 3);
  const lang = () => (document.documentElement.lang === "en" ? "en" : "ar");

  /* ---------- 1. KPI counters ---------- */
  document.querySelectorAll(".kpi-value[data-count]").forEach(function (element) {
    const target = Math.max(0, parseInt(element.dataset.count, 10) || 0);
    element.textContent = String(target);
    if (reduceMotion || target === 0) return;
    // Reserve the final width first: the card never changes size while counting
    element.style.minWidth = element.getBoundingClientRect().width + "px";
    element.textContent = "0";
    const start = performance.now();
    function step(now) {
      const t = Math.min(1, (now - start) / DURATION);
      // floor until the end: the final value appears exactly when the 600 ms are over (also for small numbers)
      element.textContent = String(t < 1 ? Math.floor(target * ease(t)) : target);
      if (t < 1) requestAnimationFrame(step);
    }
    requestAnimationFrame(step);
  });

  /* ---------- 2. Instant table filters ---------- */
  const form = document.getElementById("shop-filters");
  const results = document.getElementById("shops-results");
  if (form && results && window.fetch) {
    const countBox = document.getElementById("shops-count");
    const errorBox = document.getElementById("shops-error");
    const resetLink = form.querySelector("[data-action=reset-filters]");
    const search = form.elements.q;
    form.classList.add("is-live");   // Hides "Apply" (CSS): changes apply by themselves
    let sequence = 0;
    let controller = null;
    let timer = null;

    function filterParams(page) {
      const params = new URLSearchParams();
      const q = search.value.trim();
      if (q !== "") params.set("q", q);
      ["status", "plan"].forEach(name => { if (form.elements[name].value !== "") params.set(name, form.elements[name].value); });
      if (form.elements.sort.value !== "newest") params.set("sort", form.elements.sort.value);
      if (page > 1) params.set("page", String(page));
      return params;
    }

    async function update(page) {
      const params = filterParams(page || 1);
      const query = params.toString();
      history.replaceState(history.state, "", "/admin.php" + (query ? "?" + query : "") + "#shops");
      const mine = ++sequence;
      if (controller) controller.abort();   // The older request is not needed any more
      controller = new AbortController();
      results.setAttribute("aria-busy", "true");
      results.classList.add("is-loading");
      errorBox.hidden = true;
      try {
        params.set("partial", "shops");
        const response = await fetch("/admin.php?" + params.toString(), {
          credentials: "same-origin", headers: { Accept: "application/json" }, signal: controller.signal,
        });
        if (!response.ok) throw new Error("HTTP " + response.status);
        const data = await response.json();
        if (mine !== sequence) return;       // A newer request was sent meanwhile: never show older results
        results.innerHTML = data.html;
        countBox.innerHTML = data.count;
        if (resetLink) resetLink.hidden = !data.filtered;
      } catch (error) {
        if (error.name === "AbortError" || mine !== sequence) return;
        errorBox.hidden = false;
      } finally {
        if (mine === sequence) {
          results.removeAttribute("aria-busy");
          results.classList.remove("is-loading");
        }
      }
    }

    ["status", "plan", "sort"].forEach(name => form.elements[name].addEventListener("change", () => update(1)));
    search.addEventListener("input", function () {
      clearTimeout(timer);
      timer = setTimeout(() => update(1), 300);
    });
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      clearTimeout(timer);
      update(1);
    });
    if (resetLink) {
      resetLink.addEventListener("click", function (event) {
        event.preventDefault();
        clearTimeout(timer);
        search.value = "";
        form.elements.status.value = "";
        form.elements.plan.value = "";
        form.elements.sort.value = "newest";
        update(1);
        search.focus();
      });
    }
    results.addEventListener("click", function (event) {
      const link = event.target.closest("a[data-page]");
      if (!link) return;
      event.preventDefault();
      update(parseInt(link.dataset.page, 10) || 1).then(() => {
        document.getElementById("shops").scrollIntoView({ block: "start", behavior: reduceMotion ? "auto" : "smooth" });
      });
    });
  }

  /* ---------- 3. Summary charts ---------- */
  const SVG = "http://www.w3.org/2000/svg";
  const STORAGE = "musagh_admin_chart_";
  const TYPES = ["bars", "columns", "doughnut"];

  function text(tag, className, ar, en) {
    const element = document.createElement(tag);
    if (className) element.className = className;
    element.dataset.ar = ar;
    element.dataset.en = en;
    element.textContent = lang() === "en" ? en : ar;
    return element;
  }
  function link(item, className) {
    const a = document.createElement("a");
    a.href = item.href;
    if (className) a.className = className;
    a.setAttribute("aria-label", (lang() === "en" ? item.en : item.ar) + ": " + item.value);
    return a;
  }
  // Set the final size on the next frames so the CSS transition runs from zero
  function grow(apply) {
    if (reduceMotion) { apply(); return; }
    requestAnimationFrame(() => requestAnimationFrame(apply));
  }

  function bars(items, max) {
    const list = document.createElement("ul");
    list.className = "bar-list";
    items.forEach(item => {
      const li = document.createElement("li");
      const a = link(item);
      a.removeAttribute("aria-label");
      const track = document.createElement("span");
      track.className = "bar-track";
      if (item.value > 0) {
        const fill = document.createElement("span");
        fill.className = "bar-fill";
        fill.style.backgroundColor = item.color;
        fill.style.inlineSize = "0%";
        track.append(fill);
        grow(() => { fill.style.inlineSize = Math.round(100 * item.value / max) + "%"; });
      }
      const value = document.createElement("span");
      value.className = "bar-value num";
      value.textContent = String(item.value);
      a.append(text("span", "bar-label", item.ar, item.en), track, value);
      li.append(a);
      list.append(li);
    });
    return list;
  }

  function columns(items, max) {
    const list = document.createElement("ul");
    list.className = "column-chart";
    items.forEach(item => {
      const li = document.createElement("li");
      const a = link(item, "column-item");
      const value = document.createElement("span");
      value.className = "column-value num";
      value.textContent = String(item.value);
      const area = document.createElement("span");
      area.className = "column-area";
      const bar = document.createElement("span");
      bar.className = "column-bar";
      bar.style.backgroundColor = item.color;
      bar.style.blockSize = "0%";
      if (item.value > 0) {
        area.append(bar);
        grow(() => { bar.style.blockSize = Math.max(3, Math.round(100 * item.value / max)) + "%"; });
      }
      a.append(value, area, text("span", "column-label", item.ar, item.en));
      li.append(a);
      list.append(li);
    });
    return list;
  }

  function doughnut(items) {
    const total = items.reduce((sum, item) => sum + item.value, 0);
    const wrap = document.createElement("div");
    wrap.className = "doughnut";
    const svg = document.createElementNS(SVG, "svg");
    svg.setAttribute("viewBox", "0 0 120 120");
    svg.setAttribute("class", "doughnut-svg");
    svg.setAttribute("aria-hidden", "true");
    const r = 46;
    const c = 2 * Math.PI * r;
    const base = document.createElementNS(SVG, "circle");
    base.setAttribute("cx", "60"); base.setAttribute("cy", "60"); base.setAttribute("r", String(r));
    base.setAttribute("class", "doughnut-track");
    svg.append(base);
    let offset = 0;
    const gap = items.filter(i => i.value > 0).length > 1 ? 1.5 : 0;   // a thin gap between slices
    items.forEach(item => {
      if (item.value <= 0) return;
      const length = c * item.value / total;
      const slice = document.createElementNS(SVG, "circle");
      slice.setAttribute("cx", "60"); slice.setAttribute("cy", "60"); slice.setAttribute("r", String(r));
      slice.setAttribute("class", "doughnut-slice");
      slice.style.stroke = item.color;
      slice.style.strokeDasharray = "0 " + c;
      slice.style.strokeDashoffset = String(-offset);
      svg.append(slice);
      const visible = Math.max(0, length - gap);
      grow(() => { slice.style.strokeDasharray = visible + " " + (c - visible); });
      offset += length;
    });
    const centre = document.createElement("div");
    centre.className = "doughnut-centre";
    const number = document.createElement("strong");
    number.className = "num";
    number.textContent = String(total);
    centre.append(number, text("span", "", "الإجمالي", "Total"));
    const figure = document.createElement("div");
    figure.className = "doughnut-figure";
    figure.append(svg, centre);
    const legend = document.createElement("ul");
    legend.className = "chart-legend";
    items.forEach(item => {
      const li = document.createElement("li");
      const a = link(item);
      a.removeAttribute("aria-label");
      const swatch = document.createElement("span");
      swatch.className = "legend-swatch";
      swatch.style.backgroundColor = item.color;
      const value = document.createElement("span");
      value.className = "legend-value num";
      value.textContent = String(item.value);
      a.append(swatch, text("span", "legend-label", item.ar, item.en), value);
      li.append(a);
      legend.append(li);
    });
    wrap.append(figure, legend);
    return wrap;
  }

  document.querySelectorAll(".summary-chart[data-chart]").forEach(function (box) {
    let items;
    try { items = JSON.parse(box.dataset.chart) || []; } catch (error) { return; }
    const body = box.querySelector(".chart-body");
    const switcher = box.querySelector(".chart-switch");
    const buttons = [...box.querySelectorAll("[data-chart-type]")];
    const key = STORAGE + box.dataset.chartId;
    let type = "bars";
    try { type = localStorage.getItem(key) || "bars"; } catch (error) { /* storage blocked: default */ }
    if (!TYPES.includes(type)) type = "bars";
    switcher.hidden = false;

    function render(newType) {
      const max = Math.max(1, ...items.map(i => i.value));
      const total = items.reduce((sum, i) => sum + i.value, 0);
      body.dataset.type = newType;
      buttons.forEach(b => b.setAttribute("aria-pressed", b.dataset.chartType === newType ? "true" : "false"));
      if (items.length === 0 || (newType === "doughnut" && total === 0)) {
        // Empty data, or a doughnut of zeros (no slices): say so, and keep the exact zero counts visible
        body.replaceChildren(text("p", "chart-empty", box.dataset.emptyAr, box.dataset.emptyEn));
        if (items.length > 0) body.append(bars(items, max));
        return;
      }
      body.replaceChildren(newType === "columns" ? columns(items, max) : newType === "doughnut" ? doughnut(items) : bars(items, max));
    }

    render(type);   // First load: animated from zero (unless reduced motion)
    buttons.forEach(button => button.addEventListener("click", function () {
      type = button.dataset.chartType;
      try { localStorage.setItem(key, type); } catch (error) { /* not remembered, still works */ }
      render(type);
    }));
  });
})();
