/*
 * Manager dashboard (overview.php).
 *  - Period: choosing one shows it straight away; a custom range waits for both dates and "Show". The branch comes from
 *    the top bar (app-shell.js), the one place to change it.
 *  - Sales trend: bars drawn from the page's own data (#dashboard-chart-data), one per day (or month). Net / gross / refunds
 *    switch. A bar opens that day's invoices in the sales reports (same branch: it is the saved scope). Only real values:
 *    empty days are empty, no smoothing, no made-up growth.
 *  - Stock by karat: items / weight switch (the bars are server-rendered links to the filtered inventory).
 *  - Tooltips on hover and keyboard focus; on touch, the first tap shows the details and the second opens the link.
 *  - Motion is a short transition, off when the system asks for reduced motion (CSS).
 */

const dashboardFilter = document.getElementById("dashboard-filter");

if (dashboardFilter) {
  const submitButton = document.getElementById("dashboard-filter-submit");
  const periodSelect = document.getElementById("dashboard-period");
  const dates = document.getElementById("dashboard-dates");
  const isCustom = () => periodSelect !== null && periodSelect.value === "custom";
  function updateCustomFields() {
    if (dates) dates.hidden = !isCustom();
    submitButton.hidden = !isCustom();
  }
  updateCustomFields();
  if (periodSelect) {
    periodSelect.addEventListener("change", () => {
      updateCustomFields();
      if (!isCustom()) dashboardFilter.submit();
    });
  }
}

const dashTip = window.chartTip || { show() {}, hide() {} };   // assets/js/chart-tip.js

/* ---------- Segmented switches (aria-pressed) ---------- */
function bindSegmented(group, onChange) {
  if (!group) return;
  const buttons = [...group.querySelectorAll("button[data-metric]")];
  buttons.forEach(b => b.addEventListener("click", () => {
    buttons.forEach(x => x.setAttribute("aria-pressed", String(x === b)));
    onChange(b.dataset.metric);
  }));
}

/* ---------- Stock by karat: items / weight ---------- */
bindSegmented(document.querySelector("[data-karat-metric]"), metric => {
  const list = document.querySelector("[data-chart='karats']");
  if (list) list.dataset.metric = metric;
});

/* ---------- Sales trend (SVG bars) ---------- */
(() => {
  const host = document.querySelector("[data-trend-chart]");
  const source = document.getElementById("dashboard-chart-data");
  if (!host || !source) return;
  const data = JSON.parse(source.textContent);
  const NS = "http://www.w3.org/2000/svg";
  const money = fils => (fils / 1000).toLocaleString("en-US", { minimumFractionDigits: 3, maximumFractionDigits: 3 });
  const short = fils => {
    const v = fils / 1000;
    return Math.abs(v) >= 1000 ? (v / 1000).toLocaleString("en-US", { maximumFractionDigits: 1 }) + "k" : v.toLocaleString("en-US", { maximumFractionDigits: 0 });
  };
  const LABELS = { net: ["الصافي", "Net"], gross: ["الإجمالي", "Gross"], refunds: ["المستردات", "Refunds"] };
  let metric = "net";

  // "Nice" axis steps from the real range (0 is always on the axis)
  function ticks(min, max) {
    const span = Math.max(1, max - min);
    const raw = span / 4;
    const mag = Math.pow(10, Math.floor(Math.log10(raw)));
    const step = [1, 2, 2.5, 5, 10].map(m => m * mag).find(s => s >= raw);
    const out = [];
    for (let v = Math.floor(min / step) * step; v <= max + step * 0.001; v += step) out.push(v);
    return out;
  }

  function draw() {
    const points = data.points;
    const values = points.map(p => p[metric]);
    const width = Math.max(320, host.clientWidth);
    const height = 240;
    const pad = { top: 16, right: 12, bottom: 28, left: 52 };   // reserved room for the axis labels
    const plotW = width - pad.left - pad.right;
    const plotH = height - pad.top - pad.bottom;
    const max = Math.max(0, ...values);
    const min = Math.min(0, ...values);
    // Headroom above the highest bar (10%), so a bar never reaches the top edge or the text above the chart
    const axis = ticks(min < 0 ? min * 1.1 : 0, max === min ? min + 1000 : max * 1.1);
    const top = axis[axis.length - 1], bottom = axis[0];
    const y = v => pad.top + plotH - ((v - bottom) / (top - bottom || 1)) * plotH;
    const slot = plotW / points.length;
    const barW = Math.max(3, Math.min(36, slot - 2));   // 2px gap between bars

    const svg = document.createElementNS(NS, "svg");
    svg.setAttribute("viewBox", `0 0 ${width} ${height}`);
    svg.setAttribute("width", "100%");
    svg.setAttribute("height", String(height));
    svg.setAttribute("role", "group");
    svg.setAttribute("aria-label", tx("اتجاه المبيعات: ", "Sales trend: ") + tx(...LABELS[metric]));
    svg.setAttribute("direction", "ltr");

    axis.forEach(v => {   // recessive grid and labels
      const line = document.createElementNS(NS, "line");
      line.setAttribute("x1", pad.left); line.setAttribute("x2", width - pad.right);
      line.setAttribute("y1", y(v)); line.setAttribute("y2", y(v));
      line.setAttribute("class", v === 0 ? "trend-zero" : "trend-grid");
      svg.append(line);
      const label = document.createElementNS(NS, "text");
      label.setAttribute("x", pad.left - 6); label.setAttribute("y", y(v) + 4);
      label.setAttribute("text-anchor", "end"); label.setAttribute("class", "trend-axis");
      label.textContent = short(v);
      svg.append(label);
    });

    const every = Math.ceil(points.length / Math.max(1, Math.floor(plotW / 44)));   // x labels that do not collide
    points.forEach((p, i) => {
      const value = p[metric];
      const cx = pad.left + slot * i + slot / 2;
      const link = document.createElementNS(NS, "a");
      const query = new URLSearchParams({ period: "custom", from: p.from, to: p.to });
      link.setAttribute("href", data.base + "?" + query.toString());
      link.setAttribute("class", "trend-mark");
      const label = (data.unit === "day" ? p.key : p.key) + " — " + tx(...LABELS[metric]) + " " + money(value) + " " + tx("د.ب", "BHD")
        + " · " + p.invoices + " " + tx("فاتورة", "invoices");
      link.setAttribute("aria-label", label);
      link.dataset.tip = label;
      // Hit target: the whole column, larger than the bar
      const hit = document.createElementNS(NS, "rect");
      hit.setAttribute("x", cx - slot / 2); hit.setAttribute("width", slot);
      hit.setAttribute("y", pad.top); hit.setAttribute("height", plotH);
      hit.setAttribute("class", "trend-hit");
      link.append(hit);
      if (value !== 0) {
        const bar = document.createElementNS(NS, "rect");
        const y0 = y(0), y1 = y(value);
        bar.setAttribute("x", cx - barW / 2); bar.setAttribute("width", barW);
        bar.setAttribute("y", Math.min(y0, y1)); bar.setAttribute("height", Math.max(1, Math.abs(y1 - y0)));
        bar.setAttribute("rx", Math.min(4, barW / 2));
        bar.setAttribute("class", "trend-bar" + (value < 0 ? " is-negative" : ""));
        link.append(bar);
      }
      svg.append(link);
      if (i % every === 0) {
        const t = document.createElementNS(NS, "text");
        t.setAttribute("x", cx); t.setAttribute("y", height - 8);
        t.setAttribute("text-anchor", "middle"); t.setAttribute("class", "trend-axis");
        t.textContent = data.unit === "day" ? p.key.slice(8) + "/" + p.key.slice(5, 7) : p.key.slice(5) + "/" + p.key.slice(2, 4);
        svg.append(t);
      }
    });
    host.replaceChildren(svg);
  }

  bindSegmented(document.querySelector("[data-trend-metric]"), m => { metric = m; dashTip.hide(); draw(); });
  draw();
  let resizeTimer = null;
  window.addEventListener("resize", () => { clearTimeout(resizeTimer); resizeTimer = setTimeout(draw, 150); });
})();

/* ---------- Details windows (net sales details): open, close, focus back ---------- */
document.querySelectorAll("[data-open-dialog]").forEach(button => {
  const dialog = document.getElementById(button.dataset.openDialog);
  if (!dialog) return;
  button.addEventListener("click", () => dialog.showModal());
  dialog.querySelectorAll("[data-close-dialog]").forEach(c => c.addEventListener("click", () => dialog.close()));
  dialog.addEventListener("click", e => { if (e.target === dialog) dialog.close(); });
  dialog.addEventListener("close", () => button.focus());
});
