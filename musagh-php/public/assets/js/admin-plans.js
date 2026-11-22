/*
 * Administrator: plans and prices (admin-plans.php).
 *   - Monthly / yearly: changes only the prices shown (and the yearly saving line); the gold card stays the same.
 *   - Create / edit: a three-step dialog. 1 details, 2 prices and limits, 3 modules and features + review.
 *     Values stay when moving between steps; each step is checked before going on (first wrong field focused,
 *     red message under it). Saving always creates a NEW version on the server (existing ones never change).
 *     An empty price or limit is sent as "" = not configured (never turned into 0).
 *   - Archive / restore as before.
 */
const API = "/api/admin/subscription-billing.php";
const form = document.getElementById("plan-form");
const dialog = document.getElementById("plan-dialog");
const MODULES = ["reports", "insights", "transfers", "customer_display", "branch_comparison"];
const STEP_FIELDS = { 1: ["name_ar", "name_en", "code"], 2: ["monthly_price", "annual_price", "max_branches"], 3: ["modules", "features", "note"] };
let step = 1;
let isNew = true;

// Feedback as a coloured message: success green, warning amber, error red, pending/info blue (text always included)
function message(id, tone, ar, en) {
  const element = document.getElementById(id);
  element.dataset.tone = tone === "pending" ? "info" : tone;
  element.textContent = tx(ar, en);
  element.hidden = tone === "" || (ar === "" && en === "");
}

function bilingualSpan(className, ar, en) {
  const span = document.createElement("span");
  if (className) span.className = className;
  span.dataset.ar = ar;
  span.dataset.en = en;
  span.textContent = tx(ar, en);
  return span;
}

/* ---------- Monthly / yearly (pill with a sliding indicator; prices fade briefly, nothing moves) ---------- */
const CYCLE_KEY = "musagh_admin_plans_cycle";
const toggle = document.querySelector(".cycle-toggle");
const reduceMotion = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;

function fillPrice(box, cycle) {
  const value = box.dataset[cycle === "annual" ? "priceAnnual" : "priceMonthly"];
  if (!value) {
    box.replaceChildren(bilingualSpan("plan-price-missing", "السعر غير مُعدّ", "Price not configured"));   // never shown as 0
    return;
  }
  const amount = document.createElement("span");
  amount.className = "plan-price-amount num";
  amount.textContent = value;
  // Currency and period are separate translated spans (a translated span's text is replaced on a language switch)
  const unit = document.createElement("span");
  unit.className = "plan-price-unit";
  unit.append(bilingualSpan("", "د.ب", "BHD"), " ",
    cycle === "annual" ? bilingualSpan("plan-price-period", "/ سنويًا", "/ year") : bilingualSpan("plan-price-period", "/ شهريًا", "/ month"));
  const parts = [amount, unit];
  // Yearly: the saving against 12 monthly payments, only when computed from both configured prices. The line keeps its
  // place (invisible) in the monthly view, so switching never changes the card height.
  if (box.dataset.saving) {
    const line = bilingualSpan("plan-saving", "توفير " + box.dataset.saving + " د.ب (" + box.dataset.savingPercent + "%) مقارنة بالدفع الشهري",
      "Saves " + box.dataset.saving + " BHD (" + box.dataset.savingPercent + "%) compared with monthly payments");
    if (cycle !== "annual") { line.classList.add("is-reserved"); line.setAttribute("aria-hidden", "true"); }
    parts.push(line);
  }
  box.replaceChildren(...parts);
}

function showCycle(cycle, animate) {
  if (toggle) toggle.dataset.cycle = cycle;
  document.querySelectorAll(".cycle-toggle [data-cycle]").forEach(b => b.setAttribute("aria-pressed", b.dataset.cycle === cycle ? "true" : "false"));
  document.querySelectorAll(".plan-price").forEach(box => {
    if (!animate || reduceMotion) { fillPrice(box, cycle); return; }
    box.classList.add("is-changing");                      // fade out (150 ms), swap, fade in
    setTimeout(() => { fillPrice(box, cycle); box.classList.remove("is-changing"); }, 150);
  });
}
let cycle = "monthly";
try { cycle = localStorage.getItem(CYCLE_KEY) === "annual" ? "annual" : "monthly"; } catch (error) { /* default */ }
showCycle(cycle, false);
document.querySelectorAll(".cycle-toggle [data-cycle]").forEach(button => button.addEventListener("click", () => {
  if (button.dataset.cycle === cycle) return;
  cycle = button.dataset.cycle;
  try { localStorage.setItem(CYCLE_KEY, cycle); } catch (error) { /* not remembered */ }
  showCycle(cycle, true);
}));

/* ---------- The three-step dialog ---------- */
function setModulesMode(mode) {
  form.elements.modules_mode.value = mode;
  form.querySelectorAll("[name=modules_mode_choice]").forEach(r => { r.checked = r.value === mode; });
  // Not configured: every module works; the switches show that and cannot be changed (no explicit choice yet)
  form.querySelector(".module-switches").classList.toggle("is-unset", mode !== "configured");
  MODULES.forEach(m => {
    const input = form.elements["module_" + m];
    input.disabled = mode !== "configured";
    if (mode !== "configured") input.checked = true;
  });
}
form.querySelectorAll("[name=modules_mode_choice]").forEach(r => r.addEventListener("change", () => { setModulesMode(r.value); renderReview(); }));

function showStep(n) {
  step = n;
  form.querySelectorAll(".wizard-step").forEach(s => { s.hidden = Number(s.dataset.step) !== n; });
  form.querySelectorAll("[data-step-tab]").forEach(li => {
    const k = Number(li.dataset.stepTab);
    li.classList.toggle("is-done", k < n);
    if (k === n) li.setAttribute("aria-current", "step"); else li.removeAttribute("aria-current");
  });
  form.querySelector("[data-action=wizard-back]").hidden = n === 1;
  form.querySelector("[data-action=wizard-next]").hidden = n === 3;
  form.querySelector("[data-action=wizard-save]").hidden = n !== 3;
  document.getElementById("wizard-progress").textContent = tx("الخطوة " + n + " من 3", "Step " + n + " of 3");
  form.querySelector(".wizard-body").scrollTop = 0;
  if (n === 3) renderReview();
}

function setError(name, code) {
  const input = form.elements[name];
  const box = form.querySelector("[data-error-for='" + name + "']");
  if (box) box.textContent = code ? t("field." + code) : "";
  if (input && input.setAttribute) {
    if (code) input.setAttribute("aria-invalid", "true"); else input.removeAttribute("aria-invalid");
  }
}

/** Checks one step; returns the first wrong field (or null). Messages use the same field.* texts as the server. */
function checkStep(n) {
  const errors = {};
  const v = name => (form.elements[name].value || "").trim();
  if (n === 1) {
    if (v("name_ar") === "") errors.name_ar = "required";
    if (v("name_en") === "") errors.name_en = "required";
    if (isNew && !/^[a-z][a-z0-9_]{1,39}$/.test(v("code"))) errors.code = v("code") === "" ? "required" : "invalid_code";
  }
  if (n === 2) {
    ["monthly_price", "annual_price"].forEach(name => {
      if (v(name) !== "" && !/^\d{1,7}(\.\d{1,3})?$/.test(v(name))) errors[name] = "invalid_amount";
    });
    if (v("max_branches") !== "" && (!/^\d+$/.test(v("max_branches")) || Number(v("max_branches")) < 1 || Number(v("max_branches")) > 1000)) errors.max_branches = "invalid_number";
  }
  if (n === 3) {
    const bad = form.elements.features_text.value.split("\n").filter(l => l.trim() !== "").some(l => { const p = l.split("|"); return !(p[0] || "").trim() || !(p[1] || "").trim(); });
    if (bad) errors.features = "both_languages";
  }
  STEP_FIELDS[n].forEach(name => setError(name === "features" ? "features" : name, errors[name] || ""));
  if (errors.features) form.elements.features_text.setAttribute("aria-invalid", "true"); else form.elements.features_text.removeAttribute("aria-invalid");
  const first = Object.keys(errors)[0];
  return first ? (first === "features" ? "features_text" : first) : null;
}

function goNext() {
  const wrong = checkStep(step);
  if (wrong) { form.elements[wrong].focus(); return; }
  showStep(step + 1);
  const firstField = form.querySelector(".wizard-step:not([hidden]) input:not([type=hidden]):not([disabled]), .wizard-step:not([hidden]) textarea");
  if (firstField) firstField.focus();
}

function featureList() {
  return form.elements.features_text.value.split("\n").map(line => line.split("|")).filter(p => p.join("").trim() !== "")
    .map(p => ({ ar: (p[0] || "").trim(), en: (p[1] || "").trim() }));
}

function renderReview() {
  const list = document.getElementById("plan-review");
  const v = name => (form.elements[name].value || "").trim();
  const notSet = tx("غير مُعدّ", "not configured");
  const configured = form.elements.modules_mode.value === "configured";
  const on = MODULES.filter(m => form.elements["module_" + m].checked).length;
  const rows = [
    [tx("الاسم", "Name"), (v("name_ar") || "—") + " · " + (v("name_en") || "—") + (isNew ? " · " + (v("code") || "—") : "")],
    [tx("السعر الشهري", "Monthly"), v("monthly_price") ? v("monthly_price") + " " + tx("د.ب", "BHD") : notSet],
    [tx("السعر السنوي", "Yearly"), v("annual_price") ? v("annual_price") + " " + tx("د.ب", "BHD") : notSet],
    [tx("حد الفروع النشطة", "Active branches"), v("max_branches") || notSet],
    [tx("الوحدات", "Modules"), configured ? on + "/" + MODULES.length + " " + tx("مفعّلة", "on") : tx("غير مُعدّة (كلها تعمل)", "not configured (all work)")],
    [tx("المزايا الوصفية", "Descriptive features"), String(featureList().length)],
  ];
  list.replaceChildren(...rows.map(([label, value]) => {
    const row = document.createElement("div");
    const dt = document.createElement("dt"); dt.textContent = label;
    const dd = document.createElement("dd"); dd.textContent = value;
    row.append(dt, dd);
    return row;
  }));
}
form.addEventListener("input", () => { if (step === 3) renderReview(); });

function openPlan(values) {
  form.reset();
  clearFieldErrors(form);
  form.querySelectorAll("[aria-invalid]").forEach(e => e.removeAttribute("aria-invalid"));
  isNew = !values.plan_id;
  ["plan_id", "code", "name_ar", "name_en", "monthly_price", "annual_price", "max_branches"].forEach(name => {
    form.elements[name].value = values[name] === undefined || values[name] === null ? "" : values[name];
  });
  form.elements.note.value = "";
  form.elements.features_text.value = (values.features || []).map(f => f.ar + " | " + f.en).join("\n");
  // Modules: null = not configured; otherwise each module explicitly on / off
  const modules = values.modules || null;
  setModulesMode(modules ? "configured" : "not_configured");
  if (modules) MODULES.forEach(m => { form.elements["module_" + m].checked = modules[m] !== false; });
  form.elements.code.readOnly = !isNew;
  document.getElementById("code-field").classList.toggle("is-locked", !isNew);
  document.getElementById("plan-dialog-title").textContent = isNew ? tx("باقة جديدة", "New plan")
    : tx("تعديل الباقة: يُحفظ إصدار جديد", "Edit plan: saves a new version");
  form.querySelector("[data-save-label]").textContent = isNew ? tx("إنشاء الباقة", "Create plan") : tx("حفظ كإصدار جديد", "Save as new version");
  message("plan-message", "", "", "");
  showStep(1);
  dialog.showModal();   // Native modal: focus stays inside, Escape closes
  form.elements.name_ar.focus();
}

document.querySelector("[data-action=new-plan]").addEventListener("click", () => openPlan({}));
document.querySelectorAll("[data-action=edit-plan]").forEach(button => button.addEventListener("click", () => openPlan(JSON.parse(button.dataset.plan))));
form.querySelector("[data-action=wizard-next]").addEventListener("click", goNext);
form.querySelector("[data-action=wizard-back]").addEventListener("click", () => showStep(Math.max(1, step - 1)));
// Focus stays inside the dialog: Tab after the last control goes to the first one (and Shift+Tab the other way)
dialog.addEventListener("keydown", event => {
  if (event.key !== "Tab") return;
  const focusable = [...dialog.querySelectorAll("button, input, select, textarea, a[href], [tabindex]:not([tabindex='-1'])")]
    .filter(e => !e.disabled && e.type !== "hidden" && e.offsetParent !== null);
  if (focusable.length === 0) return;
  const first = focusable[0];
  const last = focusable[focusable.length - 1];
  if (event.shiftKey && (document.activeElement === first || !dialog.contains(document.activeElement))) {
    event.preventDefault(); last.focus();
  } else if (!event.shiftKey && (document.activeElement === last || !dialog.contains(document.activeElement))) {
    event.preventDefault(); first.focus();
  }
});
// Enter in a field of steps 1-2 means "Next", never an early save
form.addEventListener("keydown", event => {
  if (event.key === "Enter" && event.target.tagName === "INPUT" && step < 3) { event.preventDefault(); goNext(); }
});

form.addEventListener("submit", async event => {
  event.preventDefault();
  if (step !== 3 || form.dataset.busy === "1") return;
  for (const n of [1, 2, 3]) {   // Every step again: a value may have been changed and left wrong
    const wrong = checkStep(n);
    if (wrong) { showStep(n); form.elements[wrong].focus(); return; }
  }
  const values = {
    plan_id: form.elements.plan_id.value, code: form.elements.code.value.trim(),
    name_ar: form.elements.name_ar.value.trim(), name_en: form.elements.name_en.value.trim(),
    monthly_price: form.elements.monthly_price.value.trim(), annual_price: form.elements.annual_price.value.trim(),   // "" = not configured
    max_branches: form.elements.max_branches.value.trim(), note: form.elements.note.value.trim(),
    features: featureList(),
    modules: form.elements.modules_mode.value === "configured" ? Object.fromEntries(MODULES.map(m => [m, form.elements["module_" + m].checked])) : null,
  };
  form.dataset.busy = "1";
  message("plan-message", "pending", "جارٍ الحفظ…", "Saving…");
  const result = await postJson(API, Object.assign({ operation: "plan_save" }, values));
  form.dataset.busy = "0";
  if (!result.ok) {
    const fields = result.data.fields || {};
    // Show the server's field errors on their step and focus the first one
    const order = ["name_ar", "name_en", "code", "monthly_price", "annual_price", "max_branches", "modules", "features"];
    order.forEach(name => setError(name, fields[name] || ""));
    const first = order.find(name => fields[name]);
    if (first) {
      showStep(Object.keys(STEP_FIELDS).map(Number).find(n => STEP_FIELDS[n].includes(first)) || 3);
      const input = form.elements[first === "features" ? "features_text" : first];
      if (input && input.focus) input.focus();
    }
    message("plan-message", "error", errorMessage(result.data.error), errorMessage(result.data.error));
    return;
  }
  message("plan-message", "success", "حُفظ الإصدار " + result.data.version + ".", "Version " + result.data.version + " saved.");
  setTimeout(() => window.location.reload(), 700);
});

document.querySelectorAll("[data-action=plan-status]").forEach(button => button.addEventListener("click", async () => {
  const archive = button.dataset.archive === "1";
  if (archive && !window.confirm(tx("أرشفة الباقة؟ لن تُتاح لاشتراكات جديدة، والاشتراكات القائمة لا تتغير.", "Archive this plan? It cannot be chosen for new subscriptions; existing ones do not change."))) return;
  button.disabled = true;
  const result = await postJson(API, { operation: "plan_status", plan_id: Number(button.dataset.planId), archive: archive });
  button.disabled = false;
  if (!result.ok) { message("plans-message", "error", errorMessage(result.data.error), errorMessage(result.data.error)); return; }
  window.location.reload();
}));
document.querySelectorAll("[data-action=close-dialog]").forEach(button => button.addEventListener("click", () => closeDialog(button)));
