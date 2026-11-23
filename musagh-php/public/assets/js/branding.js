/*
 * Logo controls (shop logo in Settings, branch logo in Branches): upload / replace / remove.
 * The browser only does a first check (type, up to 10 MB) for a quick answer; the server checks the real content and
 * the shop ownership again, and scales large pictures down itself (no manual resizing needed). Success is shown only
 * after the server saved it; the page then reloads so the sidebar shows the new logo. On an error nothing changes.
 * Empty margins: the server checks the stored logo (transparent margins, or a white page around it); when found, a
 * before / after preview is offered. Only "Remove the margins" changes the logo (the server computes the cut again).
 */
(function () {
  const TYPES = ["image/png", "image/jpeg", "image/webp"];
  const MAX_BYTES = 10 * 1024 * 1024;
  const FLASH_KEY = "musagh_logo_flash";

  function say(control, tone, ar, en) {
    const box = control.querySelector("[data-logo-message]");
    box.dataset.tone = tone;
    box.dataset.ar = ar; box.dataset.en = en;
    box.textContent = tx(ar, en);
  }
  function why(code) {
    return {
      LOGO_TOO_LARGE: ["الملف أكبر من 10 ميغابايت. اختر ملفًا أصغر.", "The file is larger than 10 MB. Choose a smaller file."],
      LOGO_TYPE: ["الملف ليس صورة PNG أو JPEG أو WebP سليمة.", "The file is not a valid PNG, JPEG or WebP image."],
      LOGO_PIXELS: ["أبعاد الصورة كبيرة جدًا للمعالجة (أكثر من 30 مليون بكسل). صدّرها بحجم أصغر.", "The picture is too large to process (over 30 million pixels). Export it smaller."],
      LOGO_DIMENSIONS: ["الصورة صغيرة جدًا (أقل من 32 بكسل) أو عريضة/طويلة أكثر من 10 أضعاف.", "The picture is too small (under 32 pixels) or more than 10 times wider than tall (or the reverse)."],
      LOGO_COMPRESS: ["تعذّر حفظ الشعار بأقل من 1 ميغابايت دون إفساد جودته. جرّب صورة أبسط.", "The logo could not be stored under 1 MB without spoiling it. Try a simpler picture."],
      LOGO_PROCESSING_UNAVAILABLE: ["تصغير الصور غير متاح على هذا الخادم. أعد تشغيل التطبيق، أو ارفع صورة حتى 1 ميغابايت و2000 بكسل.", "Resizing is not available on this server. Restart the app, or upload a picture up to 1 MB and 2000 pixels."],
      FILE_MISSING: ["اختر ملف الصورة أولًا.", "Choose the image file first."],
      SERVICE_UNAVAILABLE: ["الشعارات غير مفعّلة بعد على هذا الخادم.", "Logos are not enabled on this server yet."],
      NOTHING_TO_TRIM: ["لا توجد هوامش فارغة لإزالتها.", "There are no empty margins to remove."],
      NOTHING_TO_REMOVE: ["لا توجد خلفية متصلة بهذا اللون حول الشعار. اختر لونًا آخر أو زد درجة التسامح.", "No background of this colour around the logo. Pick another colour or raise the tolerance."],
      BACKGROUND_WOULD_DAMAGE: ["بهذا اللون والتسامح ستُزال معظم الصورة، فلم يُطبّق شيء حفاظًا على الشعار. خفّض درجة التسامح.", "With this colour and tolerance most of the picture would be removed, so nothing was applied to protect the logo. Lower the tolerance."],
      NOTHING_TO_RESTORE: ["لا يوجد شعار أصلي محفوظ لاستعادته.", "There is no kept original logo to restore."],
    }[code] || [errorMessage(code), errorMessage(code)];
  }
  async function send(control, action, file, extra) {
    const data = new FormData();
    data.append("target", control.dataset.target);
    if (control.dataset.branchId) data.append("branch_id", control.dataset.branchId);
    data.append("action", action);
    if (file) data.append("logo", file);
    Object.entries(extra || {}).forEach(([k, v]) => data.append(k, v));
    control.querySelectorAll("button, input").forEach(el => { el.disabled = true; });
    control.setAttribute("aria-busy", "true");
    say(control, "info", "جارٍ الحفظ…", "Saving…");
    const result = await postFormData("/api/branding/logo.php", data);
    control.querySelectorAll("button, input").forEach(el => { el.disabled = false; });
    control.removeAttribute("aria-busy");
    if (!result.ok) {
      const [ar, en] = why(result.data && result.data.error);
      say(control, "error", "لم يُحفظ الشعار: " + ar, "The logo was not saved: " + en);
      return;
    }
    const done = action === "remove"
      ? (control.dataset.target === "branch" ? ["أُزيل شعار الفرع: يعود الفرع إلى شعار المحل.", "Branch logo removed: the branch uses the shop logo again."]
                                             : ["أُزيل شعار المحل.", "The shop logo was removed."])
      : action === "trim" ? ["أُزيلت الهوامش الفارغة حول الشعار.", "The empty margins around the logo were removed."]
      : action === "bg_remove" ? ["حُفظت نسخة شفافة من الشعار. الأصل محفوظ ويمكن استعادته، وألوان المحل لم تتغير.", "A transparent version of the logo was saved. The original is kept and can be restored; the shop colours did not change."]
      : action === "bg_restore" ? ["استُعيد الشعار الأصلي.", "The original logo was restored."]
      : ["تم حفظ الشعار.", "The logo was saved."];
    const image = result.data && result.data.image;
    if (image && image.resized) {
      done[0] += ` صُغّر تلقائيًا من ${image.original_width}×${image.original_height} إلى ${image.width}×${image.height} بكسل دون قص.`;
      done[1] += ` Scaled down automatically from ${image.original_width}×${image.original_height} to ${image.width}×${image.height} pixels, nothing cropped.`;
    }
    try {
      sessionStorage.setItem(FLASH_KEY, JSON.stringify({ key: control.dataset.target + (control.dataset.branchId || ""), text: done }));
      // A new shop logo: the colours panel suggests a theme from it after the reload (preview only, not saved)
      if (action === "upload" && control.dataset.target === "shop") sessionStorage.setItem("musagh_theme_from_logo", "1");
    } catch { /* no message after reload */ }
    window.location.reload();
  }
  document.querySelectorAll("[data-logo-control]").forEach(function (control) {
    const input = control.querySelector("[data-logo-file]");
    input.addEventListener("change", function () {
      const file = input.files[0];
      input.value = "";
      if (!file) return;
      if (!TYPES.includes(file.type)) { const [ar, en] = why("LOGO_TYPE"); say(control, "error", ar, en); return; }
      if (file.size > MAX_BYTES) { const [ar, en] = why("LOGO_TOO_LARGE"); say(control, "error", ar, en); return; }
      send(control, "upload", file);
    });
    control.querySelector("[data-logo-remove]").addEventListener("click", function () {
      send(control, "remove", null);
    });
    const trim = control.querySelector("[data-logo-trim]");
    if (trim) {
      trim.querySelector("[data-trim-apply]").addEventListener("click", function () { send(control, "trim", null); });
      trim.querySelector("[data-trim-dismiss]").addEventListener("click", function () {
        trim.hidden = true;
        try { localStorage.setItem(DISMISS_KEY, trim.dataset.logoUrl || ""); } catch { /* asked again next time */ }
      });
    }
  });

  /* ---------- Empty margins: before / after preview ---------- */
  const DISMISS_KEY = "musagh_trim_dismissed";
  async function offerTrim(control) {
    const trim = control.querySelector("[data-logo-trim]");
    const current = control.querySelector("[data-logo-preview] img");
    if (!trim || !current || !current.getAttribute("src")) return;
    const url = current.getAttribute("src");
    try { if (localStorage.getItem(DISMISS_KEY) === url) return; } catch { /* no memory: offer it */ }
    const data = new FormData();
    data.append("target", control.dataset.target);
    if (control.dataset.branchId) data.append("branch_id", control.dataset.branchId);
    data.append("action", "trim_check");
    const result = await postFormData("/api/branding/logo.php", data);
    const found = result.ok && result.data && result.data.trim;
    if (!found) return;
    const img = new Image();
    img.src = url;
    try { await img.decode(); } catch { return; }
    const box = found.box, k = img.naturalWidth / found.width;   // same file, so k is 1; kept for safety
    const canvas = document.createElement("canvas");
    canvas.width = Math.round(box.width * k); canvas.height = Math.round(box.height * k);
    canvas.getContext("2d").drawImage(img, box.x * k, box.y * k, box.width * k, box.height * k, 0, 0, canvas.width, canvas.height);
    const before = trim.querySelector("[data-trim-before]"), after = trim.querySelector("[data-trim-after]");
    before.style.setProperty("--logo-ratio", String(found.width / found.height));
    after.style.setProperty("--logo-ratio", String(box.width / box.height));
    before.querySelector("img").src = url;
    after.querySelector("img").src = canvas.toDataURL("image/png");
    trim.dataset.logoUrl = url;
    trim.hidden = false;
    if (window.MusaghLogo) { window.MusaghLogo.check(before); window.MusaghLogo.check(after); }
  }
  // Green confirmation after the reload (only once the server saved it)
  let justUploaded = null;
  try {
    const flash = JSON.parse(sessionStorage.getItem(FLASH_KEY) || "null");
    justUploaded = flash && flash.key;
    sessionStorage.removeItem(FLASH_KEY);
    if (flash) {
      document.querySelectorAll("[data-logo-control]").forEach(function (control) {
        if (control.dataset.target + (control.dataset.branchId || "") === flash.key) say(control, "success", flash.text[0], flash.text[1]);
      });
    }
  } catch { /* nothing to show */ }
  /* ---------- Background removal: original / transparent preview, saved only on request ---------- */
  const BG_DISMISS_KEY = "musagh_bg_dismissed";
  function bgPost(control, action, extra) {
    const data = new FormData();
    data.append("target", control.dataset.target);
    if (control.dataset.branchId) data.append("branch_id", control.dataset.branchId);
    data.append("action", action);
    Object.entries(extra || {}).forEach(([k, v]) => data.append(k, v));
    return postFormData("/api/branding/logo.php", data);
  }
  function bgText(box, ar, en) { const p = box.querySelector("[data-bg-text]"); p.dataset.ar = ar; p.dataset.en = en; p.textContent = tx(ar, en); }
  async function bgPreview(control) {
    const box = control.querySelector("[data-logo-bg]");
    const apply = box.querySelector("[data-bg-apply]");
    apply.disabled = true;
    const color = box.querySelector("[data-bg-color]").value, tolerance = box.querySelector("[data-bg-tolerance]").value;
    const result = await bgPost(control, "bg_preview", { color, tolerance });
    const after = box.querySelector("[data-bg-after] img");
    if (!result.ok) {
      after.removeAttribute("src");
      const [ar, en] = why(result.data && result.data.error);
      say(control, "warning", ar, en);
      return;
    }
    after.src = result.data.preview;
    const pct = Math.round(result.data.removed * 100);
    say(control, "info", "المعاينة: ستُزال " + pct + "% من الصورة (الخلفية المتصلة بالحواف فقط). لم يُحفظ شيء بعد.",
      "Preview: " + pct + "% of the picture would be removed (only the background connected to the edges). Nothing is saved yet.");
    apply.disabled = false;
  }
  async function offerBackground(control) {
    const box = control.querySelector("[data-logo-bg]");
    const current = control.querySelector("[data-logo-preview] img");
    if (!box || !current || !current.getAttribute("src")) return;
    const url = current.getAttribute("src");
    const result = await bgPost(control, "bg_check");
    if (!result.ok) return;
    const check = result.data.background;
    const open = control.querySelector("[data-bg-open]"), restore = control.querySelector("[data-bg-restore]");
    restore.hidden = !result.data.can_restore;
    if (check.state === "transparent") return;   // nothing around the logo to remove
    box.querySelector("[data-bg-before] img").src = url;
    box.querySelector("[data-bg-color]").value = check.color;
    box.querySelector("[data-bg-tolerance]").value = check.tolerance;
    box.querySelector("[data-bg-tolerance-value]").textContent = check.tolerance;
    const show = () => { box.hidden = false; open.hidden = true; bgPreview(control); };
    open.onclick = show;
    if (check.state === "simple") {
      bgText(box, "حول الشعار خلفية بلون واحد. هذه معاينة بعد إزالتها فقط؛ لا تُمس الحروف أو التفاصيل المغلقة أو الألوان المشابهة داخل الشعار:",
        "There is a single-colour background around the logo. Preview with only that background removed; lettering, enclosed details and similar colours inside the logo are kept:");
      let dismissed = false;
      try { dismissed = localStorage.getItem(BG_DISMISS_KEY) === url; } catch { /* offer it */ }
      if (dismissed) { open.hidden = false; return; }
      show();
    } else {
      bgText(box, "الخلفية ليست لونًا واحدًا (صورة أو تدرج)، فالإزالة التلقائية غير مناسبة. يمكنك اختيار لون الخلفية ودرجة التسامح ومعاينة النتيجة قبل الحفظ.",
        "The background is not a single colour (a photo or a gradient), so automatic removal is not suitable. You can pick the background colour and tolerance and preview the result before saving.");
      box.querySelector("[data-bg-controls]").hidden = false;
      open.hidden = false;
    }
  }
  document.querySelectorAll("[data-logo-control]").forEach(function (control) {
    const box = control.querySelector("[data-logo-bg]");
    if (!box) return;
    const range = box.querySelector("[data-bg-tolerance]");
    const apply = box.querySelector("[data-bg-apply]");
    range.addEventListener("input", () => { box.querySelector("[data-bg-tolerance-value]").textContent = range.value; apply.disabled = true; });
    box.querySelector("[data-bg-color]").addEventListener("input", () => { apply.disabled = true; });
    box.querySelector("[data-bg-preview]").addEventListener("click", () => bgPreview(control));
    apply.addEventListener("click", () => send(control, "bg_remove", null, { color: box.querySelector("[data-bg-color]").value, tolerance: range.value }));
    box.querySelector("[data-bg-dismiss]").addEventListener("click", () => {
      box.hidden = true;
      control.querySelector("[data-bg-open]").hidden = false;
      say(control, "", "", "");
      try { localStorage.setItem(BG_DISMISS_KEY, control.querySelector("[data-logo-preview] img").getAttribute("src") || ""); } catch { /* asked again */ }
    });
    control.querySelector("[data-bg-restore]").addEventListener("click", () => send(control, "bg_restore", null));
  });
  // Background check: the shop logo on Settings, and a branch logo right after it was uploaded
  document.querySelectorAll("[data-logo-control][data-has-own='1']").forEach(function (control) {
    if (control.dataset.target === "shop" || justUploaded === control.dataset.target + (control.dataset.branchId || "")) offerBackground(control);
  });

  // Margins check: the shop logo on Settings, and a branch logo right after it was uploaded (not every branch card)
  document.querySelectorAll("[data-logo-control][data-has-own='1']").forEach(function (control) {
    if (control.dataset.target === "shop" || justUploaded === control.dataset.target + (control.dataset.branchId || "")) offerTrim(control);
  });
})();
