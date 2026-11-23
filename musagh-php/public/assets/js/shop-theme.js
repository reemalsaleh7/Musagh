/*
 * Settings -> Shop identity -> colours (shop manager).
 *  - "Suggest from the logo" (and automatically right after a new logo is uploaded) reads the logo in this browser
 *    (canvas, no external service): transparent and near-white pixels are ignored, the most present colours win.
 *    The dominant colour is NOT used literally on large surfaces: three refined palettes are offered -
 *    "Calm" (darker, less saturated, previewed by default), "Dark" and "Logo colours" (closest to the logo) -
 *    each keeping a bright logo colour as the small accent. The logo itself is never recoloured.
 *    A monochrome logo gets neutral palettes; a logo without usable colours gets Musagh's.
 *  - The readability status is one short line; the ratios are in the collapsed "Contrast details".
 *  - Every change is PREVIEWED at once on this page only (CSS variables on <body>); nothing is saved and no other
 *    session changes until "Apply theme". "Cancel preview" goes back to the saved colours.
 *  - The readability rules are the server's (src/theme.php): brand vs content >= 3:1, text on brand >= 4.5:1, accent vs
 *    brand >= 3:1 and text on accent >= 4.5:1. A failing colour shows why and offers the nearest accessible colour.
 *    The server checks again on save and refuses failing colours.
 */
(function () {
  const root = document.querySelector("[data-theme-control]");
  if (!root) return;
  const MUSAGH = { primary: "#591a23", accent: "#c09652" };
  const SURFACE = "#f7f8fa", DARK = "#111827";
  const saved = root.dataset.primary ? { primary: root.dataset.primary, accent: root.dataset.accent || "" } : null;
  const $ = sel => root.querySelector(sel);
  const primaryPick = $("[data-theme-primary]"), primaryHex = $("[data-theme-primary-hex]");
  const accentPick = $("[data-theme-accent]"), accentHex = $("[data-theme-accent-hex]"), accentAuto = $("[data-theme-accent-auto]");
  const checksBox = $("[data-theme-checks]"), note = $("[data-theme-note]"), message = $("[data-theme-message]");
  const status = $("[data-theme-status]"), optionsBox = $("[data-theme-options]");
  let options = [];   // the three suggestions from the last logo reading
  let mode = "keep";   // keep (saved), preview (unsaved colours), reset (Musagh, unsaved)

  /* ---------- Colour maths (same as src/theme.php) ---------- */
  const rgb = h => [1, 3, 5].map(i => parseInt(h.slice(i, i + 2), 16));
  const hex = c => "#" + c.map(v => Math.max(0, Math.min(255, Math.round(v))).toString(16).padStart(2, "0")).join("");
  const lum = h => { const c = rgb(h).map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; };
  const contrast = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
  function hsl(h) {
    const [r, g, b] = rgb(h).map(v => v / 255), max = Math.max(r, g, b), min = Math.min(r, g, b), l = (max + min) / 2;
    if (max === min) return [0, 0, l];
    const d = max - min, s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
    const hh = max === r ? (g - b) / d + (g < b ? 6 : 0) : max === g ? (b - r) / d + 2 : (r - g) / d + 4;
    return [hh * 60, s, l];
  }
  function fromHsl(h, s, l) {
    l = Math.max(0, Math.min(1, l));
    if (s === 0) return hex([l * 255, l * 255, l * 255]);
    const q = l < 0.5 ? l * (1 + s) : l + s - l * s, p = 2 * l - q;
    const f = t => { t = t < 0 ? t + 1 : t > 1 ? t - 1 : t; return t < 1 / 6 ? p + (q - p) * 6 * t : t < 1 / 2 ? q : t < 2 / 3 ? p + (q - p) * (2 / 3 - t) * 6 : p; };
    h /= 360;
    return hex([f(h + 1 / 3) * 255, f(h) * 255, f(h - 1 / 3) * 255]);
  }
  function adjust(h, dir, ok) {
    const [hh, s, l] = hsl(h);
    for (let i = 0; i <= 100; i++) { const c = fromHsl(hh, s, l + dir * i / 100); if (ok(c)) return c; }
    return null;
  }
  const textOn = bg => contrast(bg, "#ffffff") >= contrast(bg, DARK) ? "#ffffff" : DARK;
  const brandOk = b => contrast(b, SURFACE) >= 3 && contrast(b, textOn(b)) >= 4.5;
  const accentOk = (a, b) => contrast(a, b) >= 3 && contrast(a, textOn(a)) >= 4.5;
  function problems(p, a) {
    const out = {};
    if (!brandOk(p)) out.primary = adjust(p, -1, brandOk);
    const b = out.primary || p;
    if (a && !accentOk(a, b)) { const up = lum(a) >= lum(b); out.accent = adjust(a, up ? 1 : -1, c => accentOk(c, b)) || adjust(a, up ? -1 : 1, c => accentOk(c, b)); }
    return out;
  }
  function tokens(p, a) {
    const on = textOn(p), [h, s, l] = hsl(p);
    const ink = adjust(p, -1, c => contrast(c, SURFACE) >= 4.5 && contrast(c, "#ffffff") >= 4.5) || DARK;
    const mix = (x, y, t) => hex(rgb(x).map((v, i) => v + (rgb(y)[i] - v) * t));
    let muted = mix(on, p, 0.18); if (contrast(muted, p) < 3) muted = on;
    const accent = a || (accentOk(MUSAGH.accent, p) ? MUSAGH.accent : on);
    return { "--brand": p, "--on-brand": on, "--brand-hover": fromHsl(h, s, l < 0.12 ? l + 0.08 : l - 0.07), "--brand-ink": ink,
      "--brand-soft": mix(ink, "#ffffff", 0.92), "--on-frame": on, "--on-frame-muted": muted, "--on-frame-strong": on,
      "--frame-veil": on === "#ffffff" ? "rgb(255 255 255 / 0.10)" : "rgb(17 24 39 / 0.08)", "--accent-color": accent, "--on-accent": textOn(accent) };
  }
  const NAMES = Object.keys(tokens(MUSAGH.primary, MUSAGH.accent));

  /* ---------- Preview (this page only) ---------- */
  function setMusaghMarks(dark) {
    document.querySelectorAll(".sidebar img[src*='/brand/musagh-']").forEach(img => {
      img.src = img.src.replace(dark ? "_ivory" : "_burgundy", dark ? "_burgundy" : "_ivory");
    });
  }
  let logoTimer = 0;
  function preview(p, a) {
    if (p === null) { NAMES.forEach(n => document.body.style.removeProperty(n)); setMusaghMarks(false); }
    else {
      const t = tokens(p, a);
      NAMES.forEach(n => document.body.style.setProperty(n, t[n]));
      setMusaghMarks(t["--on-frame"] === DARK);
    }
    // The logo's backing depends on the frame colour: check again after the colour transition
    clearTimeout(logoTimer);
    logoTimer = setTimeout(() => { if (window.MusaghLogo) window.MusaghLogo.refresh(); }, 260);
  }
  function say(el, tone, ar, en) { el.dataset.tone = tone; el.dataset.ar = ar; el.dataset.en = en; el.textContent = ar || en ? tx(ar, en) : ""; }
  const ratio = v => v.toFixed(2).replace(/\.00$/, "") + ":1";

  function current() {
    const p = primaryHex.value.trim().toLowerCase();
    const a = accentAuto.checked ? "" : accentHex.value.trim().toLowerCase();
    return { p, a };
  }
  function render() {
    const { p, a } = current();
    const valid = /^#[0-9a-f]{6}$/.test(p) && (a === "" || /^#[0-9a-f]{6}$/.test(a));
    checksBox.replaceChildren();
    $("[data-theme-apply]").disabled = !valid || mode === "keep";
    $("[data-theme-cancel]").hidden = mode === "keep";
    if (!valid) { say(note, "error", "اكتب اللون بصيغة ‎#RRGGBB.", "Type the colour as #RRGGBB."); say(status, "", "", ""); return; }
    const b = p, on = textOn(b), acc = a || tokens(p, a)["--accent-color"];
    const rows = [
      [contrast(b, SURFACE) >= 3, "حدّ الإطار مع المحتوى", "Frame edge against the content", contrast(b, SURFACE), "3:1"],
      [contrast(b, on) >= 4.5, "النص على لون المحل", "Text on the shop colour", contrast(b, on), "4.5:1"],
      [contrast(acc, b) >= 3, "اللون المميز على لون المحل", "Accent on the shop colour", contrast(acc, b), "3:1"],
      [contrast(acc, textOn(acc)) >= 4.5, "النص على اللون المميز", "Text on the accent", contrast(acc, textOn(acc)), "4.5:1"],
    ];
    rows.forEach(([ok, ar, en, value, need]) => {
      const li = document.createElement("li");
      li.className = ok ? "is-ok" : "is-fail";
      li.textContent = (ok ? "✓ " : "✗ ") + tx(ar, en) + " · " + ratio(value) + " (" + tx("المطلوب ", "needs ") + need + ")";
      checksBox.append(li);
    });
    const allOk = rows.every(r => r[0]);
    say(status, allOk ? "ok" : "fail", allOk ? "✓ الألوان مقروءة" : "✗ بعض الألوان غير مقروءة", allOk ? "✓ The colours are readable" : "✗ Some colours are not readable");
    const issues = problems(b, a || null);
    const fix = $("[data-theme-fix]");
    if (Object.keys(issues).length) {
      const parts = [];
      if (issues.primary) parts.push(tx("لون المحل ", "shop colour ") + issues.primary);
      if (issues.accent) parts.push(tx("اللون المميز ", "accent ") + issues.accent);
      say(note, "warning", "هذه الألوان لا تحقق حد القراءة. أقرب بديل مقروء: " + parts.join("، "), "These colours fail the readability minimum. Nearest readable: " + parts.join(", "));
      fix.hidden = false;
      fix.onclick = () => { if (issues.primary) setPrimary(issues.primary); if (issues.accent) setAccent(issues.accent); changed(); };
      $("[data-theme-apply]").disabled = true;
    } else {
      fix.hidden = true;
      // One message at a time: the suggestion message already says it is a preview
      const quiet = mode === "keep" || (message.dataset.tone === "info" && message.textContent !== "");
      say(note, quiet ? "" : "info", quiet ? "" : "معاينة فقط على هذه الصفحة: لم تُحفظ، ولا تتغير شاشات الفروع حتى تضغط «تطبيق الثيم».",
        quiet ? "" : "Preview on this page only: not saved, and the branches do not change until you press “Apply theme”.");
      if (mode === "keep" && !saved) preview(null); else preview(b, a || null);   // no theme: Musagh's exact colours
    }
  }
  function setPrimary(c) { primaryPick.value = c; primaryHex.value = c; }
  function setAccent(c) { if (c) { accentAuto.checked = false; accentPick.value = c; accentHex.value = c; accentPick.disabled = accentHex.disabled = false; } }
  function changed() { if (mode !== "reset") mode = "preview"; render(); }
  function markOption(id) { optionsBox.querySelectorAll("[data-option]").forEach(b => b.setAttribute("aria-checked", String(b.dataset.option === id))); }
  // A manual change keeps the manual colours: the suggestions are deselected and their message goes away
  function manual() { markOption(""); if (message.dataset.tone === "info") say(message, "", "", ""); }
  [primaryPick, primaryHex, accentPick, accentHex, accentAuto].forEach(el => el.addEventListener("input", manual));
  accentAuto.addEventListener("change", manual);

  primaryPick.addEventListener("input", () => { primaryHex.value = primaryPick.value; mode = "preview"; render(); });
  primaryHex.addEventListener("input", () => { if (/^#[0-9a-fA-F]{6}$/.test(primaryHex.value.trim())) primaryPick.value = primaryHex.value.trim().toLowerCase(); mode = "preview"; render(); });
  accentPick.addEventListener("input", () => { accentHex.value = accentPick.value; mode = "preview"; render(); });
  accentHex.addEventListener("input", () => { if (/^#[0-9a-fA-F]{6}$/.test(accentHex.value.trim())) accentPick.value = accentHex.value.trim().toLowerCase(); mode = "preview"; render(); });
  accentAuto.addEventListener("change", () => { accentPick.disabled = accentHex.disabled = accentAuto.checked; mode = "preview"; render(); });
  $("[data-theme-customize]").addEventListener("click", function () {
    const box = $("[data-theme-fields]"); box.hidden = !box.hidden; this.setAttribute("aria-expanded", String(!box.hidden));
    if (!box.hidden) primaryPick.focus();
  });
  $("[data-theme-reset]").addEventListener("click", () => {
    setPrimary(MUSAGH.primary); accentAuto.checked = true; accentPick.disabled = accentHex.disabled = true; accentHex.value = MUSAGH.accent; accentPick.value = MUSAGH.accent;
    mode = saved ? "reset" : "keep"; markOption(""); render(); preview(null);
    if (saved) say(note, "info", "معاينة ألوان مُصاغ: اضغط «تطبيق الثيم» لاعتمادها للمحل وفروعه.", "Previewing Musagh's colours: press “Apply theme” to use them for the shop and its branches.");
  });
  $("[data-theme-cancel]").addEventListener("click", () => {
    mode = "keep"; markOption("");
    setPrimary(saved ? saved.primary : MUSAGH.primary);
    if (saved && saved.accent) setAccent(saved.accent); else { accentAuto.checked = true; accentPick.disabled = accentHex.disabled = true; }
    preview(saved ? saved.primary : null, saved ? saved.accent || null : null);
    render(); say(message, "", "", "");
  });

  /* ---------- Colours from the logo (canvas, local) ---------- */
  function extract(img) {
    const size = 96, scale = Math.min(1, size / Math.max(img.naturalWidth, img.naturalHeight));
    const w = Math.max(1, Math.round(img.naturalWidth * scale)), h = Math.max(1, Math.round(img.naturalHeight * scale));
    const canvas = document.createElement("canvas"); canvas.width = w; canvas.height = h;
    const ctx = canvas.getContext("2d", { willReadFrequently: true }); ctx.drawImage(img, 0, 0, w, h);
    const data = ctx.getImageData(0, 0, w, h).data, buckets = new Map();
    let used = 0;
    for (let i = 0; i < data.length; i += 4) {
      if (data[i + 3] < 200) continue;                                   // transparent: ignored
      const [r, g, b] = [data[i], data[i + 1], data[i + 2]];
      if (Math.min(r, g, b) > 232) continue;                               // near-white background: ignored
      used++;
      const key = (r >> 4) + "," + (g >> 4) + "," + (b >> 4);
      const e = buckets.get(key) || { n: 0, r: 0, g: 0, b: 0 }; e.n++; e.r += r; e.g += g; e.b += b; buckets.set(key, e);
    }
    const list = [...buckets.values()].map(e => { const c = hex([e.r / e.n, e.g / e.n, e.b / e.n]); const [hh, s, l] = hsl(c); return { c, n: e.n, h: hh, s, l, w: e.n * (0.35 + s) }; })
      .filter(x => x.n >= used * 0.01).sort((x, y) => y.w - x.w);
    if (used < 20 || list.length === 0) return { kind: "empty" };
    const first = list[0];
    if (first.s < 0.12 && list.every(x => x.s < 0.12)) {
      // Monochrome: a neutral palette built from the logo's darkest grey
      const dark = list.slice().sort((x, y) => x.l - y.l)[0].c;
      const primary = brandOk(dark) ? dark : adjust(dark, -1, brandOk) || "#2f3437";
      return { kind: "mono", primary, accent: adjust("#9aa3ad", 1, c => accentOk(c, primary)) || "" };
    }
    const accentCandidate = list.slice(1).find(x => (Math.abs(x.h - first.h) > 30 || Math.abs(x.l - first.l) > 0.3) && x.s >= 0.12);
    return { kind: "colour", primary: first.c, accent: accentCandidate ? accentCandidate.c : "" };
  }
  /* Refined palettes: large surfaces get a darker, calmer version of the logo's main hue; the bright logo colour
     stays for small accents. Every palette is made readable (same rules as the server) before it is offered. */
  function readable(p, a) {
    const issues = problems(p, a || null);
    const primary = issues.primary || p;
    let accent = a ? (issues.accent === undefined ? a : issues.accent) : "";
    if (accent === null) accent = "";   // no readable version of that accent: the automatic one is used
    return { primary, accent, adjusted: Boolean(issues.primary || issues.accent) };
  }
  function palettes(result) {
    const [h, s, l] = hsl(result.primary);
    const clamp = (v, lo, hi) => Math.max(lo, Math.min(hi, v));
    let calm, dark, logo;
    if (result.kind === "mono") {
      calm = readable(fromHsl(h, Math.min(s, 0.08), 0.27), result.accent);
      dark = readable(fromHsl(h, Math.min(s, 0.08), 0.14), result.accent);
      logo = readable(result.primary, result.accent);
    } else {
      const bright = result.accent || result.primary;   // a vivid logo colour, kept for small accents
      calm = readable(fromHsl(h, clamp(s * 0.5, 0.12, 0.38), clamp(l, 0.2, 0.27)), bright);
      dark = readable(fromHsl(h, clamp(s * 0.6, 0.12, 0.45), Math.min(l, 0.15)), bright);
      logo = readable(result.primary, result.accent);
    }
    return [
      Object.assign({ id: "calm", ar: "هادئ", en: "Calm" }, calm),
      Object.assign({ id: "dark", ar: "داكن", en: "Dark" }, dark),
      Object.assign({ id: "logo", ar: "ألوان الشعار", en: "Logo colours" }, logo),
    ];
  }
  function showOptions(list) {
    options = list;
    optionsBox.replaceChildren();
    list.forEach(o => {
      const b = document.createElement("button");
      b.type = "button"; b.className = "theme-option"; b.dataset.option = o.id;
      b.setAttribute("role", "radio"); b.setAttribute("aria-checked", "false");
      const sw = document.createElement("span"); sw.className = "theme-swatch"; sw.setAttribute("aria-hidden", "true");
      const i1 = document.createElement("i"); i1.style.backgroundColor = o.primary;
      const i2 = document.createElement("i"); i2.style.backgroundColor = o.accent || tokens(o.primary, null)["--accent-color"];
      sw.append(i1, i2);
      const label = document.createElement("span"); label.dataset.ar = o.ar; label.dataset.en = o.en; label.textContent = tx(o.ar, o.en);
      b.append(sw, label);
      b.addEventListener("click", () => chooseOption(o.id));
      optionsBox.append(b);
    });
    optionsBox.hidden = list.length === 0;
  }
  function chooseOption(id) {
    const o = options.find(x => x.id === id);
    if (!o) return;
    setPrimary(o.primary);
    if (o.accent) setAccent(o.accent); else { accentAuto.checked = true; accentPick.disabled = accentHex.disabled = true; }
    mode = "preview"; render(); markOption(id);
  }
  // Arrow keys move between the three suggestions (radio group)
  optionsBox.addEventListener("keydown", e => {
    if (!["ArrowLeft", "ArrowRight", "ArrowUp", "ArrowDown"].includes(e.key)) return;
    const buttons = [...optionsBox.querySelectorAll("[data-option]")], i = buttons.indexOf(document.activeElement);
    if (i < 0) return;
    e.preventDefault();
    const forward = e.key === "ArrowDown" || (e.key === (document.dir === "rtl" || document.documentElement.dir === "rtl" ? "ArrowLeft" : "ArrowRight"));
    const next = buttons[(i + (forward ? 1 : buttons.length - 1)) % buttons.length];
    next.focus(); chooseOption(next.dataset.option);
  });

  /* The palette saved with the logo (read from the ORIGINAL upload, so a removed background colour is still offered) */
  let savedPalette = [];
  try { savedPalette = JSON.parse(root.dataset.logoPalette || "[]"); } catch { savedPalette = []; }
  function fromPalette(list) {
    // Same choice as extract(): near-white ignored for the shop colour, saturated and present colours first
    const items = list.map(x => { const [hh, s, l] = hsl(x.hex); return { c: x.hex, n: x.share, h: hh, s, l, w: x.share * (0.35 + s) }; })
      .filter(x => Math.min(...rgb(x.c)) <= 232).sort((x, y) => y.w - x.w);
    if (items.length === 0) return { kind: "empty" };
    const first = items[0];
    if (items.every(x => x.s < 0.12)) {
      const dark = items.slice().sort((x, y) => x.l - y.l)[0].c;
      const primary = brandOk(dark) ? dark : adjust(dark, -1, brandOk) || "#2f3437";
      return { kind: "mono", primary, accent: adjust("#9aa3ad", 1, c => accentOk(c, primary)) || "" };
    }
    const accentCandidate = items.slice(1).find(x => (Math.abs(x.h - first.h) > 30 || Math.abs(x.l - first.l) > 0.3) && x.s >= 0.12);
    return { kind: "colour", primary: first.c, accent: accentCandidate ? accentCandidate.c : "" };
  }
  const swatches = $("[data-logo-swatches]");
  if (swatches && savedPalette.length) {
    savedPalette.forEach(x => {
      const b = document.createElement("button");
      b.type = "button"; b.className = "theme-chip"; b.style.backgroundColor = x.hex;
      b.dataset.arTitle = "استخدام " + x.hex + " لونًا للمحل (معاينة)"; b.dataset.enTitle = "Use " + x.hex + " as the shop colour (preview)";
      b.title = tx(b.dataset.arTitle, b.dataset.enTitle);
      b.setAttribute("aria-label", b.title);
      b.addEventListener("click", () => {
        const fixed = readable(x.hex, null);
        setPrimary(fixed.primary); manual(); mode = "preview"; render();
        if (fixed.adjusted) say(message, "info", "عُدّل اللون قليلًا ليبقى مقروءًا.", "The colour was adjusted slightly to stay readable.");
      });
      swatches.append(b);
    });
    swatches.hidden = false;
  }

  async function suggestFromLogo(auto) {
    const src = root.dataset.logoUrl;
    if (!src) { say(message, "info", "لا يوجد شعار بعد. ارفع شعارًا أو اختر الألوان يدويًا.", "No logo yet. Upload one, or choose the colours yourself."); return; }
    let result;
    if (savedPalette.length) {
      result = fromPalette(savedPalette);   // the original's colours, saved with the logo
    } else {
      const img = new Image();
      img.decoding = "async";
      img.src = src;
      try { await img.decode(); } catch { say(message, "error", "تعذّرت قراءة الشعار.", "The logo could not be read."); return; }
      result = extract(img);
    }
    if (result.kind === "empty") {
      say(message, "info", "الشعار لا يحتوي ألوانًا واضحة (شفاف أو أبيض). اقترحنا ألوان مُصاغ.", "The logo has no clear colours (transparent or white). Musagh's colours are suggested.");
      showOptions([]);
      setPrimary(MUSAGH.primary); accentAuto.checked = true; accentPick.disabled = accentHex.disabled = true;
      mode = "preview"; render();
      return;
    }
    showOptions(palettes(result));
    chooseOption("calm");   // "Calm" is previewed first; nothing is saved
    const adjusted = options.some(o => o.adjusted) ? [" عُدّلت الألوان لتبقى مقروءة.", " Adjusted to stay readable."] : ["", ""];
    say(message, "info", (result.kind === "mono" ? "الشعار أحادي اللون: اقترحنا ألوانًا محايدة منه. " : auto ? "شعار جديد: اقترحنا ثلاث لوحات منه. " : "ثلاث لوحات مقترحة من الشعار. ")
        + "المعاينة الآن: «هادئ». اختر غيرها أو خصّص الألوان، ولا يُحفظ شيء قبل «تطبيق الثيم»." + adjusted[0],
      (result.kind === "mono" ? "The logo is monochrome: neutral colours from it are suggested. " : auto ? "New logo: three palettes are suggested from it. " : "Three palettes suggested from the logo. ")
        + "Previewing “Calm”. Pick another or customize; nothing is saved before “Apply theme”." + adjusted[1]);
    say(note, "", "", "");   // the message above already says it is a preview
  }
  $("[data-theme-suggest]").addEventListener("click", () => suggestFromLogo(false));

  /* ---------- Apply (server) ---------- */
  $("[data-theme-apply]").addEventListener("click", async function () {
    const button = this; if (button.disabled) return;
    button.disabled = true; button.setAttribute("aria-busy", "true");
    const { p, a } = current();
    const body = mode === "reset" ? { action: "reset" } : { action: "save", primary: p, accent: a || null };
    const result = await postJson("/api/branding/theme.php", body);
    button.removeAttribute("aria-busy");
    if (!result.ok) {
      button.disabled = false;
      const s = result.data && result.data.suggestions;
      if (s) say(message, "error", "لم يُحفظ: الألوان لا تحقق حد القراءة. أقرب بديل: " + Object.values(s).filter(Boolean).join("، "), "Not saved: the colours fail the readability minimum. Nearest readable: " + Object.values(s).filter(Boolean).join(", "));
      else say(message, "error", "لم يُحفظ الثيم: " + errorMessage(result.data && result.data.error), "The theme was not saved: " + errorMessage(result.data && result.data.error));
      return;
    }
    try { sessionStorage.setItem("musagh_theme_flash", mode === "reset" ? "reset" : "saved"); } catch { /* no message after reload */ }
    window.location.reload();
  });

  /* ---------- Start ---------- */
  setPrimary(saved ? saved.primary : MUSAGH.primary);
  if (saved && saved.accent) setAccent(saved.accent); else { accentAuto.checked = true; accentPick.disabled = accentHex.disabled = true; accentHex.value = MUSAGH.accent; accentPick.value = MUSAGH.accent; }
  render();
  try {
    const flash = sessionStorage.getItem("musagh_theme_flash"); sessionStorage.removeItem("musagh_theme_flash");
    if (flash) say(message, "success", flash === "reset" ? "أُعيدت ألوان مُصاغ للمحل وكل فروعه." : "طُبّق الثيم على المحل وكل فروعه.",
      flash === "reset" ? "Musagh's colours are back for the shop and all its branches." : "The theme is applied to the shop and all its branches.");
    if (sessionStorage.getItem("musagh_theme_from_logo") === "1") { sessionStorage.removeItem("musagh_theme_from_logo"); suggestFromLogo(true); }
  } catch { /* nothing to show */ }
})();
