/*
 * Gold Prices page (gold-prices.php): the chart and the calculator.
 *
 * Chart: the RECORDED price history (the last saved price of each hour, /src/gold_rates.php list_gold_rate_history)
 * as a line, with a karat choice and the periods that have data. Karats the provider did not price are derived from
 * the recorded 24K price with the same rule the page uses (24K x karat / 24) and the chart says so. When there is not
 * enough history (fewer than two points), it shows a bar chart of the CURRENT prices by karat, clearly labelled.
 * Nothing is invented: no trends, percentages or forecasts.
 *
 * Calculator: weight + karat -> raw gold value at once, with the server's rule and rounding:
 * karat rate = 24K (karat 24) or round(24K x karat / 24); value = round(weight in mg x rate / 1000). Only with a fresh
 * real price (the same "fresh" status the server uses); otherwise it says why. The form still works without JavaScript.
 */
(() => {
  const panel = document.getElementById("gold-chart-panel");
  if (!panel) return;
  const SVG = "http://www.w3.org/2000/svg";
  const history = JSON.parse(panel.dataset.history || "{}");
  let rate24 = panel.dataset.rate24 ? Number(panel.dataset.rate24) : null;
  let fresh = false;
  let current = null;   // display prices by karat from the latest rate
  const karatSelect = document.getElementById("gold-chart-karat");
  const periods = document.getElementById("gold-chart-periods");
  const chart = document.getElementById("gold-chart");
  const title = document.getElementById("gold-chart-title");
  const note = document.getElementById("gold-chart-note");
  const table = document.getElementById("gold-chart-table");
  let hours = 720;   // 30 days: everything the chart holds
  const reduceMotion = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  const roundDiv = (n, d) => Math.sign(n) * Math.floor((2 * Math.abs(n) + d) / (2 * d));
  const bhd = fils => (fils / 1000).toFixed(3).replace(/\B(?=(\d{3})+(?!\d))/g, ",");
  const el = (name, attrs) => { const e = document.createElementNS(SVG, name); for (const k in attrs) e.setAttribute(k, attrs[k]); return e; };
  const timeLabel = (iso, withDate) => {
    const d = new Date(iso);
    const opts = withDate ? { month: "2-digit", day: "2-digit", timeZone: "Asia/Bahrain" } : { hour: "2-digit", minute: "2-digit", hour12: false, timeZone: "Asia/Bahrain" };
    return new Intl.DateTimeFormat("en-GB", opts).format(d);
  };

  /** Points for a karat: its own recorded prices, or the 24K ones derived with 24K x karat / 24. */
  function series(karat) {
    const own = history[karat] || [];
    if (own.length >= 2 || karat === "24") return { points: own, derived: false };
    return { points: (history["24"] || []).map(([t, f]) => [t, roundDiv(f * Number(karat), 24)]), derived: true };
  }
  function inPeriod(points) {
    if (!hours || points.length === 0) return points;
    const end = new Date(points[points.length - 1][0]).getTime();
    return points.filter(([t]) => end - new Date(t).getTime() <= hours * 3600 * 1000);
  }
  const spanHours = points => points.length < 2 ? 0 : (new Date(points[points.length - 1][0]) - new Date(points[0][0])) / 3600000;

  function fillTable(head, rows) {
    table.tHead.rows[0].cells[0].textContent = head[0];
    table.tHead.rows[0].cells[1].textContent = head[1];
    const body = table.tBodies[0];
    body.replaceChildren();
    rows.forEach(([a, b]) => { const tr = body.insertRow(); tr.insertCell().textContent = a; const c = tr.insertCell(); c.textContent = b; c.className = "num"; });
  }

  function drawLine(points, karat, derived) {
    const W = 640, H = 260, L = 64, R = 16, T = 16, B = 34;
    const values = points.map(p => p[1]);
    let min = Math.min(...values), max = Math.max(...values);
    if (min === max) { min -= 500; max += 500; }
    const pad = (max - min) * 0.1; min -= pad; max += pad;
    const t0 = new Date(points[0][0]).getTime(), t1 = new Date(points[points.length - 1][0]).getTime() || t0 + 1;
    const x = t => L + (W - L - R) * ((new Date(t).getTime() - t0) / Math.max(1, t1 - t0));
    const y = v => T + (H - T - B) * (1 - (v - min) / (max - min));
    const svg = el("svg", { viewBox: `0 0 ${W} ${H}`, class: "gold-chart-svg", role: "img",
      "aria-label": tx("سعر الغرام ", "Price per gram ") + karat + "K" + (derived ? tx(" (محسوب من 24K)", " (derived from 24K)") : "") });
    for (let i = 0; i <= 4; i++) {   // horizontal grid + y labels
      const v = min + (max - min) * i / 4, yy = y(v);
      svg.append(el("line", { x1: L, x2: W - R, y1: yy, y2: yy, class: "gold-grid" }));
      const label = el("text", { x: L - 8, y: yy + 4, class: "gold-axis", "text-anchor": "end" }); label.textContent = bhd(Math.round(v)); svg.append(label);
    }
    const withDate = spanHours(points) > 36;
    const ticks = Math.min(5, points.length);
    for (let i = 0; i < ticks; i++) {   // x labels
      const p = points[Math.round(i * (points.length - 1) / Math.max(1, ticks - 1))];
      const label = el("text", { x: x(p[0]), y: H - 10, class: "gold-axis", "text-anchor": "middle" }); label.textContent = timeLabel(p[0], withDate); svg.append(label);
    }
    const d = points.map((p, i) => (i ? "L" : "M") + x(p[0]).toFixed(1) + " " + y(p[1]).toFixed(1)).join(" ");
    const path = el("path", { d, class: "gold-line" });
    svg.append(path);
    const last = points[points.length - 1];
    const dot = el("circle", { cx: x(last[0]), cy: y(last[1]), r: 4, class: "gold-dot" });
    const tip = el("title", {}); tip.textContent = timeLabel(last[0], true) + " " + timeLabel(last[0], false) + " · " + bhd(last[1]);
    dot.append(tip); svg.append(dot);
    chart.replaceChildren(svg);
    if (!reduceMotion) {
      const length = path.getTotalLength();
      path.style.strokeDasharray = length; path.style.strokeDashoffset = length;
      requestAnimationFrame(() => { path.style.transition = "stroke-dashoffset 0.6s ease-out"; path.style.strokeDashoffset = "0"; });
    }
    fillTable([tx("الوقت (البحرين)", "Time (Bahrain)"), tx("د.ب / غرام", "BHD / gram")],
      points.slice().reverse().map(p => [timeLabel(p[0], true) + " " + timeLabel(p[0], false), bhd(p[1])]));
  }

  function drawBars() {
    const karats = ["24", "22", "21", "18", "14"].filter(k => current && current[k] !== undefined);
    if (karats.length === 0) { chart.replaceChildren(); note.textContent = tx("لا يتوفر سعر ذهب حقيقي بعد.", "No real gold price is available yet."); return; }
    const W = 640, H = 260, L = 16, R = 16, T = 28, B = 34, max = Math.max(...karats.map(k => current[k]));
    const slot = (W - L - R) / karats.length, bw = Math.min(64, slot * 0.55);
    const rtl = document.documentElement.dir === "rtl";
    const svg = el("svg", { viewBox: `0 0 ${W} ${H}`, class: "gold-chart-svg", role: "img", "aria-label": tx("الأسعار الحالية حسب العيار", "Current prices by karat") });
    svg.append(el("line", { x1: L, x2: W - R, y1: H - B, y2: H - B, class: "gold-grid" }));
    karats.forEach((k, i) => {
      const cx = rtl ? W - R - slot * (i + 0.5) : L + slot * (i + 0.5);
      const h = (H - T - B) * current[k] / max;
      const bar = el("rect", { x: cx - bw / 2, y: H - B - h, width: bw, height: h, rx: 6, class: "gold-bar" + (k === "24" ? " is-top" : "") });
      if (!reduceMotion) { bar.style.transformOrigin = `${cx}px ${H - B}px`; bar.style.animation = "gold-bar-in 0.5s ease-out"; }
      const value = el("text", { x: cx, y: H - B - h - 8, class: "gold-value", "text-anchor": "middle" }); value.textContent = bhd(current[k]);
      const label = el("text", { x: cx, y: H - 12, class: "gold-axis", "text-anchor": "middle" }); label.textContent = k + "K";
      svg.append(bar, value, label);
    });
    chart.replaceChildren(svg);
    fillTable([tx("العيار", "Karat"), tx("د.ب / غرام", "BHD / gram")], karats.map(k => [k + "K", bhd(current[k])]));
  }

  function render() {
    const karat = karatSelect.value;
    const all = series(karat);
    const hasHistory = (history["24"] || []).length >= 2;
    karatSelect.hidden = !hasHistory;
    periods.hidden = !hasHistory;
    if (!hasHistory) {
      title.textContent = tx("الأسعار الحالية حسب العيار", "Current prices by karat");
      note.textContent = tx("لا يوجد سجل أسعار كافٍ لرسم تغيّر السعر بعد، لذلك تُعرض أسعار اليوم فقط للمقارنة بين العيارات.",
        "There is not enough recorded price history yet to chart changes, so only today's prices are shown to compare karats.");
      drawBars();
      return;
    }
    // Periods: offer only the ones the recorded data covers (the longest one shows everything there is)
    const span = spanHours(all.points);
    const buttons = [...periods.querySelectorAll("button")];
    buttons.forEach(b => { const h = Number(b.dataset.hours); b.disabled = span < (h === 24 ? 0 : h / 4); });
    // The chosen period needs data; otherwise the longest one the data covers
    if (buttons.find(b => Number(b.dataset.hours) === hours)?.disabled) {
      hours = Number(buttons.filter(b => !b.disabled).pop().dataset.hours);
    }
    buttons.forEach(b => b.setAttribute("aria-pressed", String(Number(b.dataset.hours) === hours)));
    const points = inPeriod(all.points);
    title.textContent = tx("سجل السعر ", "Price history ") + karat + "K";
    note.textContent = (all.derived ? tx("محسوب من سعر 24K المسجّل (24K × العيار ÷ 24). ", "Derived from the recorded 24K price (24K × karat ÷ 24). ") : "")
      + tx("آخر سعر محفوظ في كل ساعة، كما سُجّل. لا توقعات.", "The last saved price of each hour, as recorded. No forecasts.");
    if (points.length < 2) { chart.replaceChildren(); note.textContent += " " + tx("لا توجد نقاط كافية في هذه الفترة.", "Not enough points in this period."); return; }
    drawLine(points, karat, all.derived);
  }

  periods.addEventListener("click", event => {
    const b = event.target.closest("button[data-hours]");
    if (!b || b.disabled) return;
    hours = Number(b.dataset.hours);
    render();
  });
  karatSelect.addEventListener("change", render);
  document.addEventListener("languagechange", () => { render(); calculate(); });

  /* ---------- Calculator ---------- */
  const form = document.getElementById("gold-calc-form");
  const weight = document.getElementById("field-weight");
  const karatField = document.getElementById("field-karat");
  const error = document.getElementById("gold-calc-error");
  const value = document.getElementById("gold-calc-value");
  const detail = document.getElementById("gold-calc-detail");
  const unavailable = document.getElementById("gold-calc-unavailable");
  const more = document.querySelector(".gold-calc-more");

  /** "12.5" -> 12500 mg (up to 5 whole digits and 3 decimals, like the server), or null. */
  function readMg(text) {
    const m = /^(\d{1,5})(?:\.(\d{1,3}))?$/.exec(text.trim().replace("٫", ".").replace(/[٠-٩]/g, c => String(c.charCodeAt(0) - 1632)));
    if (!m) return null;
    const mg = Number(m[1]) * 1000 + Number((m[2] || "").padEnd(3, "0"));
    return mg > 0 ? mg : null;
  }
  function calculate() {
    const text = weight.value;
    if (more && (text !== weight.defaultValue || karatField.value !== karatField.querySelector("[selected]")?.value)) more.hidden = true;   // the old estimate no longer matches
    if (text.trim() === "") { error.textContent = ""; weight.removeAttribute("aria-invalid"); value.textContent = "—"; detail.textContent = ""; unavailable.hidden = true; return; }
    const mg = readMg(text);
    if (mg === null) {
      error.textContent = tx("أدخل وزنًا صحيحًا بالغرام (حتى 3 أرقام عشرية).", "Enter a valid weight in grams (up to 3 decimals).");
      weight.setAttribute("aria-invalid", "true"); value.textContent = "—"; detail.textContent = ""; return;
    }
    error.textContent = ""; weight.removeAttribute("aria-invalid");
    if (rate24 === null || !fresh) { value.textContent = "—"; detail.textContent = ""; unavailable.hidden = false; return; }
    unavailable.hidden = true;
    const k = Number(karatField.value);
    const karatRate = k === 24 ? rate24 : roundDiv(rate24 * k, 24);
    value.textContent = bhd(roundDiv(mg * karatRate, 1000));
    detail.textContent = tx("سعر الغرام ", "Rate per gram ") + k + "K: " + bhd(karatRate);
  }
  form.addEventListener("submit", event => { event.preventDefault(); calculate(); });
  weight.addEventListener("input", calculate);
  karatField.addEventListener("change", calculate);

  // The latest price from the panel (gold-rate.js): chart bars, calculator rate and its freshness
  document.addEventListener("goldratechange", event => {
    const data = event.detail;
    fresh = data.status === "fresh";
    current = data.rate ? data.rate.display_fils_per_gram : null;
    rate24 = data.rate ? Number(data.rate.fils_per_gram["24"]) : null;
    render();
    if (weight.value.trim() !== "") calculate();
  });
  // The panel's first render ran before this script: start from the same data
  try {
    const initial = JSON.parse(document.getElementById("gold-rate-panel").dataset.initial);
    fresh = initial.status === "fresh";
    current = initial.rate ? initial.rate.display_fils_per_gram : null;
    if (initial.rate) rate24 = Number(initial.rate.fils_per_gram["24"]);
  } catch {}
  render();
  if (weight.value.trim() !== "") calculate();
})();
