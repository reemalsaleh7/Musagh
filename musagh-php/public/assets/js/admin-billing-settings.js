/*
 * Billing settings (platform administrator): a four-step form on one page.
 *
 * - Only the current step is shown. Values live in the one form, so they are kept between steps; nothing is sent before
 *   "Save settings" on step 4. "Next" checks only the current step (the server checks everything again on save).
 * - Steps already reached can be opened again from the progress indicator or from the "Edit" links of the review.
 * - Tax: neither option is selected while the tax was never chosen; the rate and the registration number show only with VAT.
 * - Reminder days are chips (1 to 120 days, at most 6, no duplicates), sent as "30,7,1" like before.
 * - Save: one request (operation settings_save); the button is disabled while it runs. Field errors from the server open
 *   the step of the first one and focus it; the entered values stay. After a successful save the page reloads and shows a
 *   green message (kept for one load in sessionStorage). Leaving with unsaved changes asks first.
 */
(function () {
  const form = document.getElementById("billing-settings-form");
  if (!form) return;
  const saved = JSON.parse(form.dataset.saved || "{}");
  const STEPS = 4;
  const FLASH_KEY = "musagh_billing_settings_flash";
  const FIELD_STEP = { company_name_ar: 1, company_name_en: 1, company_cr_number: 1, company_email: 1, company_address_ar: 1, company_address_en: 1,
    company_phone: 1, tax_mode: 2, tax_rate_percent: 2, company_vat_number: 2, payment_terms_days: 3, grace_days: 3, access_enforcement: 3, reminder_days: 3 };
  const backButton = document.getElementById("step-back");
  const nextButton = document.getElementById("step-next");
  const saveButton = document.getElementById("settings-save");
  const counter = document.getElementById("step-counter");
  const message = document.getElementById("settings-message");
  const remindersInput = document.getElementById("bs-reminders");
  let step = 1;
  let reached = 1;
  let saving = false;

  /* ---------- Messages ---------- */
  function showMessage(tone, ar, en) {
    const span = document.createElement("span");
    span.dataset.ar = ar; span.dataset.en = en; span.textContent = tx(ar, en);
    message.dataset.tone = tone;
    // The same icons as the page's other messages: a check for success, a crossed circle for errors
    const shape = tone === "success" ? '<circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/>' : '<circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/>';
    const icon = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    icon.setAttribute("class", "icon admin-msg-icon"); icon.setAttribute("viewBox", "0 0 24 24"); icon.setAttribute("aria-hidden", "true");
    icon.setAttribute("fill", "none"); icon.setAttribute("stroke", "currentColor"); icon.setAttribute("stroke-width", "2");
    icon.setAttribute("stroke-linecap", "round"); icon.setAttribute("stroke-linejoin", "round");
    icon.innerHTML = shape;
    message.setAttribute("role", tone === "error" ? "alert" : "status");
    message.replaceChildren(icon, span);
    message.hidden = false;
  }
  try {
    const flash = JSON.parse(sessionStorage.getItem(FLASH_KEY) || "null");
    sessionStorage.removeItem(FLASH_KEY);
    if (flash) showMessage("success", flash[0], flash[1]);
  } catch (error) { /* nothing to show */ }

  /* ---------- Values ---------- */
  function checked(name) { return (form.querySelector("[name=" + name + "]:checked") || {}).value || ""; }
  function values() {
    const v = {};
    Object.keys(FIELD_STEP).forEach(name => {
      if (name === "tax_mode" || name === "access_enforcement") v[name] = checked(name);
      else v[name] = (form.elements[name].value || "").trim();
    });
    return v;
  }
  const isDirty = () => Object.keys(saved).some(name => (values()[name] || "") !== (saved[name] || ""));

  /* ---------- Errors ---------- */
  function fieldFor(name) {
    if (name === "tax_mode" || name === "access_enforcement") return form.querySelector("[name=" + name + "]");
    if (name === "reminder_days") return document.getElementById("reminder-new");
    return form.elements[name];
  }
  function setError(name, code) {
    const box = form.querySelector("[data-error-for='" + name + "']");
    if (box) box.textContent = code ? t("field." + code) : "";
    const input = fieldFor(name);
    if (!input) return;
    const group = (name === "tax_mode" || name === "access_enforcement") ? form.querySelectorAll("[name=" + name + "]") : [input];
    group.forEach(el => { if (code) el.setAttribute("aria-invalid", "true"); else el.removeAttribute("aria-invalid"); });
  }
  function clearErrors(names) { names.forEach(name => setError(name, "")); }
  function focusField(name) {
    const input = name === "tax_mode" || name === "access_enforcement" ? (form.querySelector("[name=" + name + "]:checked") || fieldFor(name)) : fieldFor(name);
    if (input) input.focus();
  }

  /* Checks of one step (the same rules as the server, so mistakes show at once; the server still decides) */
  function checkStep(n) {
    const v = values();
    const errors = {};
    if (n === 1) {
      if (v.company_email !== "" && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.company_email)) errors.company_email = "invalid_email";
      if (v.company_phone !== "" && !/^\+?[0-9 ()-]{6,20}$/.test(v.company_phone)) errors.company_phone = "invalid_phone";
    }
    if (n === 2) {
      if (v.tax_mode === "") errors.tax_mode = "invalid_choice";
      if (v.tax_mode === "vat") {
        if (v.tax_rate_percent === "") errors.tax_rate_percent = "required";
        else if (!/^\d{1,3}(\.\d{1,2})?$/.test(v.tax_rate_percent) || Number(v.tax_rate_percent) > 100) errors.tax_rate_percent = "invalid_percent";
        else if (Number(v.tax_rate_percent) === 0) errors.tax_rate_percent = "required";
        if (v.company_vat_number === "") errors.company_vat_number = "required";
      }
    }
    if (n === 3) {
      [["payment_terms_days", 120], ["grace_days", 60]].forEach(([name, max]) => {
        if (v[name] === "") errors[name] = "required";
        else if (!/^\d+$/.test(v[name]) || Number(v[name]) > max) errors[name] = "out_of_range";
      });
      if (v.access_enforcement === "") errors.access_enforcement = "invalid_choice";
    }
    return errors;
  }
  function showStepErrors(n, errors) {
    clearErrors(Object.keys(FIELD_STEP).filter(name => FIELD_STEP[name] === n));
    Object.keys(errors).forEach(name => setError(name, errors[name]));
    const first = Object.keys(FIELD_STEP).find(name => errors[name]);
    if (first) focusField(first);
    return !first;
  }

  /* ---------- Steps ---------- */
  function goTo(n, focusHeading) {
    step = Math.min(STEPS, Math.max(1, n));
    reached = Math.max(reached, step);
    form.querySelectorAll("[data-step]").forEach(section => { section.hidden = Number(section.dataset.step) !== step; });
    form.querySelectorAll("[data-step-tab]").forEach(item => {
      const k = Number(item.dataset.stepTab);
      if (k === step) item.setAttribute("aria-current", "step"); else item.removeAttribute("aria-current");
      item.classList.toggle("is-done", k < reached && k !== step);
      item.querySelector("button").disabled = k > reached;
    });
    backButton.hidden = step === 1;
    nextButton.hidden = step === STEPS;
    saveButton.hidden = step !== STEPS;
    counter.textContent = tx("الخطوة " + step + " من " + STEPS, "Step " + step + " of " + STEPS);
    if (step === STEPS) renderReview();
    if (focusHeading) {
      const title = document.getElementById("step-" + step + "-title");
      title.tabIndex = -1; title.focus();
    }
  }
  nextButton.addEventListener("click", function () {
    if (!showStepErrors(step, checkStep(step))) return;
    goTo(step + 1, true);
  });
  backButton.addEventListener("click", () => goTo(step - 1, true));
  document.addEventListener("click", function (event) {
    const link = event.target.closest("[data-goto-step]");
    if (!link) return;
    event.preventDefault();
    const n = Number(link.dataset.gotoStep);
    // The status notice may point to any step: the steps before it are reachable anyway (nothing is saved on the way)
    if (!link.closest("#billing-settings-form")) reached = Math.max(reached, n);
    if (n <= reached) goTo(n, true);
  });

  /* ---------- Conditional fields ---------- */
  function syncConditional() {
    const vat = checked("tax_mode") === "vat";
    document.getElementById("vat-fields").hidden = !vat;
    if (!vat) clearErrors(["tax_rate_percent", "company_vat_number"]);
    const unset = document.getElementById("tax-unset");
    if (unset) unset.hidden = checked("tax_mode") !== "";
    document.getElementById("restrict-effect").hidden = checked("access_enforcement") !== "restrict";
  }
  form.addEventListener("change", function (event) {
    if (event.target.name === "tax_mode" || event.target.name === "access_enforcement") { setError(event.target.name, ""); syncConditional(); }
  });
  form.addEventListener("input", function (event) {
    if (event.target.name && event.target.getAttribute("aria-invalid") === "true") setError(event.target.name, "");
  });

  /* ---------- Reminder chips ---------- */
  function reminderDays() { return remindersInput.value.split(",").map(x => parseInt(x, 10)).filter(x => x > 0); }
  function renderChips() {
    const list = document.getElementById("reminder-chips");
    list.replaceChildren();
    const days = reminderDays();
    if (days.length === 0) {
      const empty = document.createElement("li");
      empty.className = "chip-empty";
      empty.textContent = tx("لا تذكيرات", "No reminders");
      list.append(empty);
    }
    days.forEach(day => {
      const chip = document.createElement("li");
      chip.className = "chip";
      const label = document.createElement("span");
      label.textContent = tx(day + " يوم", day + (day === 1 ? " day" : " days"));
      const remove = document.createElement("button");
      remove.type = "button";
      remove.className = "chip-remove";
      remove.dataset.day = String(day);
      remove.setAttribute("aria-label", tx("إزالة تذكير " + day + " يوم", "Remove the " + day + "-day reminder"));
      remove.textContent = "×";
      chip.append(label, remove);
      list.append(chip);
    });
  }
  function setReminderDays(days) {
    remindersInput.value = days.sort((a, b) => b - a).join(",");
    renderChips();
  }
  function addReminder() {
    const input = document.getElementById("reminder-new");
    const raw = input.value.trim();
    const day = Number(raw);
    const days = reminderDays();
    let code = "";
    if (raw === "" || !/^\d+$/.test(raw) || day < 1 || day > 120) code = "out_of_range";
    else if (days.includes(day)) code = "duplicate";
    else if (days.length >= 6) code = "too_many";
    setError("reminder_days", code);
    if (code) { input.focus(); return; }
    setReminderDays(days.concat(day));
    input.value = "";
    input.focus();
  }
  document.getElementById("reminder-add").addEventListener("click", addReminder);
  document.getElementById("reminder-new").addEventListener("keydown", function (event) {
    if (event.key === "Enter") { event.preventDefault(); addReminder(); }
  });
  document.getElementById("reminder-chips").addEventListener("click", function (event) {
    const button = event.target.closest(".chip-remove");
    if (!button) return;
    const list = button.closest("ul");
    const index = Array.from(list.querySelectorAll(".chip-remove")).indexOf(button);
    setReminderDays(reminderDays().filter(d => d !== Number(button.dataset.day)));
    setError("reminder_days", "");
    // Keep the keyboard focus nearby: the next chip's remove button, else the "days" input
    const buttons = list.querySelectorAll(".chip-remove");
    (buttons[Math.min(index, buttons.length - 1)] || document.getElementById("reminder-new")).focus();
  });

  /* ---------- Review ---------- */
  const TEXT = {
    tax_mode: { "": ["لم تُختر بعد", "Not chosen yet"], none: ["بدون ضريبة", "No tax"], vat: ["ضريبة القيمة المضافة", "VAT"] },
    access_enforcement: { not_configured: ["لم يُحدد بعد (لا تقييد)", "Not decided (no restriction)"], warn_only: ["تنبيه فقط", "Warn only"],
      restrict: ["تقييد بعد أيام السماح", "Restrict after the grace days"] },
  };
  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  }
  function renderReview() {
    const v = values();
    const box = document.getElementById("review");
    box.replaceChildren();
    // What would still stop invoices with these values (the same checks as the server's readiness gaps)
    const missing = [];
    if (v.company_name_ar === "" || v.company_name_en === "") missing.push([1, "اسم الشركة بالعربية والإنجليزية", "Company name in Arabic and English"]);
    if (v.tax_mode === "") missing.push([2, "ضريبة الاشتراكات", "Subscription tax"]);
    if (v.access_enforcement === "not_configured") missing.push([3, "سياسة الوصول", "Access policy"]);
    if (missing.length) {
      const note = el("div", "admin-msg review-missing");
      note.dataset.tone = "warning";
      note.append(el("strong", "", tx("بعد الحفظ تبقى الفواتير موقوفة حتى تكمل:", "After saving, invoices stay blocked until you complete:")));
      const list = el("ul", "review-missing-list");
      missing.forEach(([n, ar, en]) => {
        const li = el("li");
        const a = el("a", "", tx(ar, en));
        a.href = "#step-" + n; a.dataset.gotoStep = String(n);
        li.append(a); list.append(li);
      });
      note.append(list);
      box.append(note);
    } else {
      const ok = el("p", "admin-msg review-ready", tx("هذه القيم تكفي لإصدار فواتير الاشتراك.", "These values are enough to issue subscription invoices."));
      ok.dataset.tone = "success";
      box.append(ok);
    }
    const days = n => n === "" ? "—" : tx(n + " يوم", n + (n === "1" ? " day" : " days"));
    const sections = [
      [1, ["بيانات الشركة", "Company details"], [
        ["company_name_ar", ["الاسم (عربي)", "Name (Arabic)"]], ["company_name_en", ["الاسم (EN)", "Name (English)"]],
        ["company_cr_number", ["السجل التجاري", "CR number"]], ["company_email", ["البريد", "Email"]],
        ["company_address_ar", ["العنوان (عربي)", "Address (Arabic)"]], ["company_address_en", ["العنوان (EN)", "Address (English)"]],
        ["company_phone", ["الهاتف", "Phone"]]]],
      [2, ["ضريبة الاشتراكات", "Subscription tax"], [["tax_mode", ["الضريبة", "Tax"]]].concat(v.tax_mode === "vat"
        ? [["tax_rate_percent", ["النسبة", "Rate"]], ["company_vat_number", ["رقم التسجيل الضريبي", "Tax registration no."]]] : [])],
      [3, ["الدفع والوصول", "Payment and access"], [["payment_terms_days", ["مهلة الدفع", "Payment due"]], ["grace_days", ["أيام السماح", "Grace days"]],
        ["access_enforcement", ["سياسة الوصول", "Access policy"]], ["reminder_days", ["التذكير (داخل التطبيق)", "Reminders (in-app)"]]]],
    ];
    const grid = el("div", "review-grid");
    sections.forEach(([n, title, rows]) => {
      const card = el("section", "review-card");
      const head = el("div", "review-card-head");
      head.append(el("h3", "", tx(title[0], title[1])));
      const edit = el("a", "review-edit", tx("تعديل", "Edit"));
      edit.href = "#step-" + n; edit.dataset.gotoStep = String(n);
      edit.setAttribute("aria-label", tx("تعديل " + title[0], "Edit " + title[1]));
      head.append(edit);
      card.append(head);
      const dl = el("dl", "review-list");
      rows.forEach(([name, label]) => {
        let shown = v[name];
        if (TEXT[name]) shown = tx(...(TEXT[name][v[name]] || ["—", "—"]));
        else if (name === "tax_rate_percent") shown = v[name] === "" ? "—" : v[name] + "%";
        else if (name === "payment_terms_days" || name === "grace_days") shown = days(v[name]);
        else if (name === "reminder_days") shown = v[name] === "" ? tx("لا تذكيرات", "No reminders") : v[name].split(",").map(d => days(d)).join(" · ");
        else if (shown === "") shown = "—";
        const changed = (v[name] || "") !== (saved[name] || "");
        const row = el("div", changed ? "is-changed" : "");
        row.append(el("dt", "", tx(label[0], label[1])));
        const dd = el("dd", "", shown);
        if (/^(company_(name_en|cr_number|email|address_en|phone|vat_number)|tax_rate_percent)$/.test(name)) dd.dir = "ltr";
        if (changed) {
          const flag = el("span", "visually-hidden", tx(" (معدّلة)", " (changed)"));
          dd.append(flag);
        }
        row.append(dd);
        dl.append(row);
      });
      card.append(dl);
      if (n === 3 && v.access_enforcement !== "not_configured") {
        const effect = el("p", "review-effect" + (v.access_enforcement === "restrict" ? " is-restrict" : ""));
        effect.textContent = v.access_enforcement === "restrict"
          ? tx("بعد " + (v.grace_days || "0") + " يوم سماح: يفتح المدير صفحة الاشتراك وفواتيره وحسابه فقط، وتتوقف حسابات الفروع. لا تُحذف أي بيانات.",
               "After " + (v.grace_days || "0") + " grace days: the manager can open only the subscription page, its invoices and their account; branch accounts stop. No data is deleted.")
          : tx("لا يُقيَّد أي محل: يظهر تنبيه فقط.", "No shop is restricted: a warning is shown only.");
        card.append(effect);
      }
      grid.append(card);
    });
    box.append(grid);
  }

  /* ---------- Save (one request, step 4 only) ---------- */
  form.addEventListener("submit", async function (event) {
    event.preventDefault();
    if (step < STEPS) { nextButton.click(); return; }   // Enter in a field = Next
    if (saving) return;
    // Every step again, in order: the first problem opens its step
    for (let n = 1; n < STEPS; n++) {
      const errors = checkStep(n);
      if (Object.keys(errors).length) { goTo(n, false); showStepErrors(n, errors); return; }
    }
    saving = true;
    saveButton.disabled = true;
    saveButton.setAttribute("aria-busy", "true");
    message.hidden = true;
    const v = values();
    const result = await postJson("/api/admin/subscription-billing.php", Object.assign({ operation: "settings_save" }, v));
    saving = false;
    saveButton.disabled = false;
    saveButton.removeAttribute("aria-busy");
    if (!result.ok) {
      const fields = result.data && result.data.fields ? result.data.fields : null;
      if (fields) {
        const first = Object.keys(FIELD_STEP).find(name => fields[name]);
        if (first) {
          goTo(FIELD_STEP[first], false);
          Object.keys(fields).forEach(name => { if (FIELD_STEP[name] === FIELD_STEP[first]) setError(name, fields[name]); });
          focusField(first);
        }
      }
      const text = errorMessage(result.data && result.data.error);
      showMessage("error", "لم تُحفظ الإعدادات: " + (fields ? "صحّح الحقول المحددة بالأحمر." : text), "The settings were not saved: " + (fields ? "fix the fields marked in red." : text));
      return;   // the entered values stay in the form
    }
    try { sessionStorage.setItem(FLASH_KEY, JSON.stringify(["حُفظت الإعدادات.", "The settings were saved."])); } catch (error) { /* no message after reload */ }
    leaving = true;
    window.location.reload();
  });

  /* ---------- Unsaved changes ---------- */
  let leaving = false;
  window.addEventListener("beforeunload", function (event) {
    if (leaving || !isDirty()) return;
    event.preventDefault();
    event.returnValue = "";
  });

  document.addEventListener("languagechange", function () {
    renderChips();
    counter.textContent = tx("الخطوة " + step + " من " + STEPS, "Step " + step + " of " + STEPS);
    if (step === STEPS) renderReview();
  });

  renderChips();
  syncConditional();
  // A link such as admin-billing-settings.php#step-2 opens that step (nothing is saved on the way)
  const fromHash = (window.location.hash.match(/^#step-([1-3])$/) || [])[1];
  if (fromHash) reached = Number(fromHash);
  goTo(fromHash ? Number(fromHash) : 1, false);
  window.addEventListener("hashchange", function () {
    const n = (window.location.hash.match(/^#step-([1-3])$/) || [])[1];
    if (!n) return;
    reached = Math.max(reached, Number(n));
    goTo(Number(n), true);
  });
})();
