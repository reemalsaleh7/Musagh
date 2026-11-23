/*
 * Settings -> Shop identity -> Shop stamp: upload / replace, remove, and "print on new invoices" (/api/branding/stamp.php).
 * Success is shown only after the server confirms (the page reloads with the new preview); errors stay visible in red.
 */
(() => {
  const root = document.querySelector("[data-stamp-control]");
  if (!root) return;
  const message = root.querySelector("[data-stamp-message]");
  const FLASH = "musagh_stamp_flash";
  const say = (tone, ar, en) => { message.dataset.tone = tone; message.textContent = tx(ar, en); };
  const why = code => ({
    LOGO_TOO_LARGE: ["الملف أكبر من 10 ميغابايت.", "The file is larger than 10 MB."],
    LOGO_TYPE: ["الملف ليس صورة PNG أو JPEG أو WebP سليمة.", "The file is not a valid PNG, JPEG or WebP image."],
    LOGO_DIMENSIONS: ["الصورة صغيرة جدًا أو أبعادها غير مناسبة.", "The picture is too small or its proportions are not suitable."],
    STAMP_MISSING: ["ارفع الختم أولًا.", "Upload the stamp first."],
  }[code] || [errorMessage(code), errorMessage(code)]);

  async function send(action, file, extra) {
    const data = new FormData();
    data.append("action", action);
    if (file) data.append("stamp", file, "stamp.png");
    Object.entries(extra || {}).forEach(([k, v]) => data.append(k, v));
    root.querySelectorAll("button, input").forEach(el => { el.disabled = true; });
    say("info", "جارٍ الحفظ…", "Saving…");
    const result = await postFormData("/api/branding/stamp.php", data);
    root.querySelectorAll("button, input").forEach(el => { el.disabled = false; });
    if (!result.ok) { const [ar, en] = why(result.data && result.data.error); say("error", "لم يُحفظ: " + ar, "Not saved: " + en); return false; }
    const done = (extra && extra.enable === "1") ? ["اعتُمد الختم المصمَّم وفُعّل للفواتير الجديدة. الفواتير السابقة لم تتغير.", "The designed stamp was approved and is used on new invoices. Earlier invoices did not change."] : {
      upload: ["حُفظ ختم المحل. فعّل «طباعة الختم» ليظهر في الفواتير الجديدة.", "The shop stamp was saved. Turn on “Print the stamp” to show it on new invoices."],
      remove: ["أُزيل ختم المحل.", "The shop stamp was removed."],
      enable: ["سيُطبع الختم على الفواتير الجديدة.", "The stamp will be printed on new invoices."],
      disable: ["لن يُطبع الختم على الفواتير الجديدة.", "The stamp will not be printed on new invoices."],
    }[action];
    try { sessionStorage.setItem(FLASH, JSON.stringify(done)); } catch { /* no message after reload */ }
    window.location.reload();
    return true;
  }
  root.querySelector("[data-stamp-file]").addEventListener("change", event => {
    const file = event.target.files[0];
    event.target.value = "";
    if (file) send("upload", file);
  });
  const toggle = root.querySelector("[data-stamp-enabled]");
  if (toggle) toggle.addEventListener("change", async () => { if (!(await send(toggle.checked ? "enable" : "disable"))) toggle.checked = !toggle.checked; });
  const remove = root.querySelector("[data-stamp-remove]");
  if (remove) remove.addEventListener("click", () => send("remove"));
  /* ---------- Stamp designer: a round stamp from the saved shop details, transparent background ---------- */
  const designer = root.querySelector("[data-stamp-designer]");
  const openButton = root.querySelector("[data-stamp-design-open]");
  if (designer && openButton) {
    const preview = designer.querySelector("[data-stamp-design-preview]");
    const custom = designer.querySelector("[data-stamp-custom-color]");
    const esc = t => String(t).replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&apos;" }[c]));
    // Font size so the text fills its arc without running past it (a rough width per character, then capped)
    const fit = (text, arc, max, per) => Math.max(11, Math.min(max, arc / Math.max(1, text.length * per)));
    function color() {
      const chosen = designer.querySelector("input[name=stamp_color]:checked");
      return chosen && chosen.value !== "custom" ? chosen.value : custom.value;
    }
    function svg() {
      const ar = designer.dataset.nameAr, en = designer.dataset.nameEn || designer.dataset.nameAr, cr = designer.dataset.cr, c = color();
      const font = "Tahoma, 'Segoe UI', Arial, sans-serif";
      const arSize = fit(ar, Math.PI * 134 * 0.92, 30, 0.58), enSize = fit(en.toUpperCase(), Math.PI * 160 * 0.9, 22, 0.66);
      return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 400" width="800" height="800">
        <defs><path id="st-top" d="M 66 200 A 134 134 0 0 1 334 200"/><path id="st-bottom" d="M 40 200 A 160 160 0 0 0 360 200"/></defs>
        <g fill="none" stroke="${c}"><circle cx="200" cy="200" r="190" stroke-width="7"/><circle cx="200" cy="200" r="178" stroke-width="2"/><circle cx="200" cy="200" r="104" stroke-width="2"/></g>
        <g fill="${c}" font-family="${font}" font-weight="700">
          <text font-size="${arSize.toFixed(1)}" direction="rtl"><textPath href="#st-top" startOffset="50%" text-anchor="middle">${esc(ar)}</textPath></text>
          <text font-size="${enSize.toFixed(1)}" letter-spacing="1" direction="ltr"><textPath href="#st-bottom" startOffset="50%" text-anchor="middle">${esc(en.toUpperCase())}</textPath></text>
          <circle cx="56" cy="200" r="5"/><circle cx="344" cy="200" r="5"/>
          <text x="200" y="186" text-anchor="middle" font-size="20" direction="rtl">السجل التجاري</text>
          <text x="200" y="220" text-anchor="middle" font-size="24" letter-spacing="1" direction="ltr">${esc(cr)}</text>
          <text x="200" y="246" text-anchor="middle" font-size="13" font-weight="400" letter-spacing="2" direction="ltr">C.R. NO.</text>
        </g></svg>`;
    }
    const draw = () => { preview.innerHTML = svg(); };
    openButton.addEventListener("click", () => {
      designer.hidden = !designer.hidden;
      openButton.setAttribute("aria-expanded", String(!designer.hidden));
      if (!designer.hidden) { draw(); designer.querySelector("input[name=stamp_color]:checked").focus(); }
    });
    designer.querySelectorAll("input[name=stamp_color]").forEach(r => r.addEventListener("change", draw));
    custom.addEventListener("input", () => { designer.querySelector("input[name=stamp_color][value=custom]").checked = true; draw(); });
    designer.querySelector("[data-stamp-design-cancel]").addEventListener("click", () => { designer.hidden = true; openButton.setAttribute("aria-expanded", "false"); openButton.focus(); });
    designer.querySelector("[data-stamp-design-approve]").addEventListener("click", async () => {
      // The browser draws the SVG (Arabic letters joined correctly) on a transparent canvas, then sends a PNG
      const image = new Image();
      image.src = "data:image/svg+xml;charset=utf-8," + encodeURIComponent(svg());
      try { await image.decode(); } catch { say("error", "تعذّر رسم الختم.", "The stamp could not be drawn."); return; }
      const canvas = document.createElement("canvas");
      canvas.width = 800; canvas.height = 800;
      canvas.getContext("2d").drawImage(image, 0, 0, 800, 800);
      const blob = await new Promise(resolve => canvas.toBlob(resolve, "image/png"));
      if (!blob) { say("error", "تعذّر رسم الختم.", "The stamp could not be drawn."); return; }
      send("upload", blob, { enable: "1" });
    });
  }

  try {
    const flash = JSON.parse(sessionStorage.getItem(FLASH) || "null");
    sessionStorage.removeItem(FLASH);
    if (flash) say("success", flash[0], flash[1]);
  } catch { /* nothing to show */ }
})();
