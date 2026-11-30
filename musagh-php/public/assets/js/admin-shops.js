/*
 * Shops page (platform administrator): instant list filters, the "Register shop" form, editing a shop and the
 * confirmed status changes (suspend / reactivate / cancel registration).
 * Row buttons use event delegation, because the rows are replaced when the filters change.
 * After a successful change the page reloads and shows a green message (kept for one page load in sessionStorage).
 */

/* ---------- Messages: success green, warning amber, error red (text + icon) ---------- */
const FLASH_KEY = "musagh_admin_shops_flash";
function showShopsMessage(tone, ar, en) {
  const box = document.getElementById("shops-message");
  if (!box) return;
  box.dataset.tone = tone;
  const span = document.createElement("span");
  span.dataset.ar = ar; span.dataset.en = en; span.textContent = tx(ar, en);
  box.replaceChildren(span);
  box.hidden = false;
}
function reloadWithMessage(ar, en, tone) {
  try { sessionStorage.setItem(FLASH_KEY, JSON.stringify({ ar: ar, en: en, tone: tone || "success" })); } catch (error) { /* message not kept */ }
  window.location.reload();
}
try {
  const flash = JSON.parse(sessionStorage.getItem(FLASH_KEY) || "null");
  sessionStorage.removeItem(FLASH_KEY);
  if (flash) showShopsMessage(["success", "warning", "info"].includes(flash.tone) ? flash.tone : "success", flash.ar, flash.en);
} catch (error) { /* nothing to show */ }

/* ---------- Instant filters: selects at once, search after 300 ms; only the table is replaced ---------- */
(function () {
  const form = document.getElementById("shop-filters");
  const results = document.getElementById("shops-results");
  if (!form || !results || !window.fetch) return;
  const countBox = document.getElementById("shops-count");
  const errorBox = document.getElementById("shops-error");
  const resetLink = form.querySelector("[data-action=reset-filters]");
  const search = form.elements.q;
  form.classList.add("is-live");   // "Apply" is hidden: changes apply by themselves
  let sequence = 0;
  let controller = null;
  let timer = null;

  function params(page) {
    const p = new URLSearchParams();
    if (search.value.trim() !== "") p.set("q", search.value.trim());
    ["status", "plan"].forEach(name => { if (form.elements[name].value !== "") p.set(name, form.elements[name].value); });
    if (form.elements.sort.value !== "newest") p.set("sort", form.elements.sort.value);
    if (page > 1) p.set("page", String(page));
    return p;
  }
  async function update(page) {
    const p = params(page || 1);
    const query = p.toString();
    history.replaceState(history.state, "", "/admin-shops.php" + (query ? "?" + query : ""));
    const mine = ++sequence;
    if (controller) controller.abort();
    controller = new AbortController();
    results.setAttribute("aria-busy", "true");
    results.classList.add("is-loading");
    errorBox.hidden = true;
    try {
      p.set("partial", "shops");
      const response = await fetch("/admin-shops.php?" + p.toString(), { credentials: "same-origin", headers: { Accept: "application/json" }, signal: controller.signal });
      if (!response.ok) throw new Error("HTTP " + response.status);
      const data = await response.json();
      if (mine !== sequence) return;   // a newer request was sent: never show older results
      results.innerHTML = data.html;
      countBox.innerHTML = data.count;
      if (resetLink) resetLink.hidden = !data.filtered;
    } catch (error) {
      if (error.name === "AbortError" || mine !== sequence) return;
      errorBox.hidden = false;
    } finally {
      if (mine === sequence) { results.removeAttribute("aria-busy"); results.classList.remove("is-loading"); }
    }
  }
  ["status", "plan", "sort"].forEach(name => form.elements[name].addEventListener("change", () => update(1)));
  search.addEventListener("input", () => { clearTimeout(timer); timer = setTimeout(() => update(1), 300); });
  form.addEventListener("submit", event => { event.preventDefault(); clearTimeout(timer); update(1); });
  if (resetLink) resetLink.addEventListener("click", event => {
    event.preventDefault(); clearTimeout(timer);
    search.value = ""; form.elements.status.value = ""; form.elements.plan.value = ""; form.elements.sort.value = "newest";
    update(1); search.focus();
  });
  results.addEventListener("click", event => {
    const link = event.target.closest("a[data-page]");
    if (!link) return;
    event.preventDefault();
    update(parseInt(link.dataset.page, 10) || 1).then(() => document.getElementById("shops").scrollIntoView({ block: "start" }));
  });
})();

const registerShopForm = document.getElementById("register-shop-form");

function todayAsInputValue() {
  return new Date().toISOString().slice(0, 10);
}

function oneYearFromToday() {
  const date = new Date();
  date.setFullYear(date.getFullYear() + 1);
  return date.toISOString().slice(0, 10);
}

// After migration 009: the first period goes through the billing service. The first press shows the quote
// (nothing saved); the second press registers. Any change to the form asks for a new preview.
const billingRegistration = registerShopForm.dataset.billing === "1";
const registerButton = document.getElementById("register-shop-submit");
let registrationPreview = null;   // { key } once the quote on screen matches the form

function setRegisterButton(previewed) {
  registerButton.textContent = previewed ? tx("تأكيد التسجيل وإرسال الدعوة", "Confirm registration and send invite")
                                         : tx("معاينة الاشتراك", "Preview the subscription");
}

function registrationValues() {
  const values = readForm(registerShopForm);
  values.plan_version_id = Number(values.plan_version_id);
  if (!values.complimentary) { delete values.complimentary_reason; delete values.complimentary_confirm; }
  return values;
}

function quoteLine(label, value) {
  const row = document.createElement("div");
  const dt = document.createElement("dt"); dt.textContent = label;
  const dd = document.createElement("dd"); dd.textContent = value;
  row.append(dt, dd);
  return row;
}

function showRegistrationQuote(quote) {
  const box = document.getElementById("reg-quote");
  const list = document.createElement("dl");
  list.className = "details-list";
  const money = fils => (fils / 1000).toFixed(3).replace(/\B(?=(\d{3})+(?!\d))/g, ",") + " " + tx("د.ب", "BHD");
  const ltr = text => "\u2066" + text + "\u2069";
  list.append(
    quoteLine(tx("الباقة", "Plan"), tx(quote.plan.name_ar, quote.plan.name_en) + " (v" + quote.plan.version + ")"),
    quoteLine(tx("التاريخ", "Dates"), ltr(quote.start_date + " → " + quote.end_date) + " · " + quote.days + tx(" يومًا", " days")),
  );
  if (quote.complimentary) {
    list.append(quoteLine(tx("السعر", "Price"), tx("مجاني بقرار إداري: لا تُصدر فاتورة", "Free by administrator decision: no invoice")),
                quoteLine(tx("السبب", "Reason"), quote.complimentary_reason));
  } else {
    list.append(
      quoteLine(tx("السعر", "Price"), quote.cycles + " × " + money(quote.unit_price_fils) + (quote.discount_fils > 0 ? " − " + money(quote.discount_fils) : "")),
      quoteLine(tx("الضريبة", "Tax"), quote.tax_mode === "vat" ? (quote.tax_rate_bp / 100) + "% · " + money(quote.tax_fils) : tx("بدون ضريبة", "No tax")),
      quoteLine(tx("الإجمالي (فاتورة تصدر مع التسجيل)", "Total (invoice issued with the registration)"), money(quote.total_fils)),
      quoteLine(tx("الاستحقاق", "Due"), ltr(quote.due_date)),
    );
  }
  box.replaceChildren(list);
  box.hidden = false;
}

function openRegisterShopDialog() {
  registerShopForm.reset();
  hideRegisterError();
  clearFieldErrors(registerShopForm);
  if (billingRegistration) {
    registrationPreview = null;
    setRegisterButton(false);
    document.getElementById("reg-quote").hidden = true;
    registerShopForm.querySelector(".complimentary-details").hidden = true;
  } else {
    registerShopForm.elements.start_date.value = todayAsInputValue();
    registerShopForm.elements.end_date.value = oneYearFromToday();
  }
  openDialog("register-shop-dialog");
}

if (billingRegistration) {
  registerShopForm.addEventListener("input", function () {
    registrationPreview = null;
    setRegisterButton(false);
    document.getElementById("reg-quote").hidden = true;
  });
  registerShopForm.querySelector("[name=complimentary]").addEventListener("change", function (event) {
    registerShopForm.querySelector(".complimentary-details").hidden = !event.target.checked;
  });
}

/* Inline check before sending: empty required fields, and at least one name (Arabic or English) for the shop and the manager.
   The server still validates everything; this only shows the errors next to the fields at once. */
function missingRegistrationFields(form) {
  const missing = {};
  form.querySelectorAll("[required]").forEach(function (input) {
    if (!input.disabled && !input.closest("[hidden]") && input.value.trim() === "") missing[input.name] = "required";
  });
  [["name_ar", "name_en"], ["manager_name_ar", "manager_name_en"]].forEach(function (pair) {
    if (form.elements[pair[0]].value.trim() === "" && form.elements[pair[1]].value.trim() === "") missing[pair[0]] = "required";
  });
  return missing;
}

/* ---------- Registration result and errors, shown INSIDE the form (the entered data is always kept) ---------- */
const registerError = document.getElementById("register-shop-error");

function showRegisterError(ar, en) {
  const span = document.createElement("span");
  span.dataset.ar = ar; span.dataset.en = en; span.textContent = tx(ar, en);
  registerError.replaceChildren(span);
  registerError.hidden = false;
  registerError.focus({ preventScroll: true });
}

function hideRegisterError() {
  registerError.hidden = true;
  registerError.replaceChildren();
}

/** One clear message per failure; the field errors are also marked next to their fields. */
function explainRegistrationError(result) {
  const code = result.data && result.data.error;
  if (result.data && result.data.fields) showFieldErrors(registerShopForm, result.data.fields);
  if (code === "CR_TAKEN") {
    showRegisterError("رقم السجل التجاري هذا مسجّل لمحل آخر. تحقق من قائمة المحلات أولًا: إذا كان هو نفس المحل فهو مسجّل بالفعل، فلا تسجّله مرة أخرى برقم مختلف.",
      "This CR number is already registered for another shop. Check the shops list first: if it is the same shop, it is already registered, so do not register it again with a different number.");
  } else if (code === "EMAIL_TAKEN") {
    showRegisterError("بريد المدير مستخدم في حساب آخر. إذا كان هذا المحل قد سُجّل من قبل فتحقق من قائمة المحلات، وإلا فاستخدم بريدًا آخر للمدير.",
      "The manager's email is used by another account. If this shop was registered before, check the shops list; otherwise use another email for the manager.");
  } else if (code === "NETWORK" || result.status >= 500 || !code) {
    // The answer was lost or the server failed: the shop may or may not be saved. The same key makes a retry safe.
    showRegisterError("تعذّر التأكد من نتيجة التسجيل. اضغط «تأكيد التسجيل» مرة أخرى دون تعديل البيانات: إذا كان المحل قد حُفظ فلن يُسجَّل مرة ثانية.",
      "The registration result could not be confirmed. Press \"Confirm registration\" again without changing the details: if the shop was saved, it will not be registered twice.");
  } else {
    // Validation, billing settings not finished (BILLING_NOT_CONFIGURED, PRICE_NOT_CONFIGURED, PLAN_NOT_CONFIGURED), ...
    const message = errorMessage(code);
    showRegisterError(message, message);
  }
}

function setRegisterBusy(busy) {
  registerButton.disabled = busy;
  registerShopForm.setAttribute("aria-busy", busy ? "true" : "false");
  if (busy) registerButton.textContent = tx("جارٍ الإرسال…", "Sending…");
  else if (billingRegistration) setRegisterButton(registrationPreview !== null);
}

/** Registered: close the form and refresh the list, with the invitation's own result. */
function finishRegistration(data) {
  document.getElementById("register-shop-dialog").close();
  if (data.duplicate) {
    reloadWithMessage("هذا التسجيل محفوظ من قبل، ولم يُنشأ محل جديد. إذا لم تصل دعوة التفعيل للمدير فاستخدم «إعادة إرسال التفعيل» من قائمة المحل.",
      "This registration was already saved; no new shop was created. If the manager did not receive the activation invitation, use \"Resend activation\" from the shop's menu.", "info");
  } else if (data.invitation_sent === false) {
    reloadWithMessage("تم تسجيل المحل، لكن تعذّر إرسال دعوة التفعيل. أعد إرسالها لاحقًا من قائمة المحل: «إعادة إرسال التفعيل».",
      "The shop was registered, but the activation invitation could not be sent. Resend it later from the shop's menu: \"Resend activation\".", "warning");
  } else {
    showActivationResult(data.development_activation_link);   // its "Done" reloads the list
  }
}

registerShopForm.addEventListener("submit", async function (event) {
  event.preventDefault();
  if (registerButton.disabled) return;   // a request is already being processed (double click, Enter key)
  hideRegisterError();
  const missing = missingRegistrationFields(registerShopForm);
  if (Object.keys(missing).length > 0) {
    showFieldErrors(registerShopForm, missing);
    const first = registerShopForm.querySelector("[aria-invalid='true']");
    if (first) first.focus();
    return;
  }
  clearFieldErrors(registerShopForm);   // Errors of an earlier attempt must not stay on screen
  setRegisterBusy(true);
  if (!billingRegistration) {
    const result = await postJson("/api/admin/register-shop.php", readForm(registerShopForm));
    setRegisterBusy(false);
    if (result.ok) finishRegistration(result.data); else explainRegistrationError(result);
    return;
  }
  const values = registrationValues();
  if (!registrationPreview) {
    const result = await postJson("/api/admin/register-shop.php", Object.assign({ preview: true }, values));
    if (!result.ok) {
      setRegisterBusy(false);
      explainRegistrationError(result);
      return;
    }
    showRegistrationQuote(result.data.quote);
    registrationPreview = { key: "reg-" + (crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2)) };
    setRegisterBusy(false);
    return;
  }
  // The same key for every retry of this previewed registration: the server returns the first result, never a second shop
  const result = await postJson("/api/admin/register-shop.php", Object.assign({ request_key: registrationPreview.key.replace(/[^A-Za-z0-9-]/g, "") }, values));
  setRegisterBusy(false);
  if (result.ok) finishRegistration(result.data); else explainRegistrationError(result);
});

document.querySelectorAll("[data-action='open-register-shop']").forEach(function (button) {
  button.addEventListener("click", openRegisterShopDialog);
});
// "Add shop" on the overview links here with ?register=1: open the same registration form
if (new URLSearchParams(window.location.search).get("register") === "1") {
  openRegisterShopDialog();
}

/* ---------- Edit shop details ---------- */

const editShopForm = document.getElementById("edit-shop-form");

function openEditShopDialog(button) {
  fillForm(editShopForm, JSON.parse(button.dataset.shop));
  openDialog("edit-shop-dialog");
}

editShopForm.addEventListener("submit", function (event) {
  event.preventDefault();
  submitForm(editShopForm, "/api/admin/update-shop.php", {}, function () {
    reloadWithMessage("حُفظت بيانات المحل.", "The shop details were saved.");
  });
});

/* ---------- Suspend / Reactivate / Cancel Registration (with confirmation) ---------- */

const shopStatusForm = document.getElementById("shop-status-form");

/** The texts of the confirmation dialog for each action: [Arabic, English]. */
const STATUS_ACTION_TEXTS = {
  suspend: {
    title: ["إيقاف المحل", "Suspend shop"],
    message: ["سيتم إيقاف دخول مدير المحل وكل حسابات الفروع فورًا، حتى من هم داخل النظام الآن. لن تُحذف أي بيانات، ويمكن إعادة التفعيل لاحقًا.",
              "The shop manager and all branch accounts will lose access immediately, including anyone signed in now. No data is deleted, and the shop can be reactivated later."],
    reason: ["سبب الإيقاف (مطلوب)", "Reason for suspension (required)"],
    confirm: ["تأكيد الإيقاف", "Confirm suspension"],
    danger: true,
  },
  reactivate: {
    title: ["إعادة تفعيل المحل", "Reactivate shop"],
    message: ["سيعود الدخول لحسابات المحل المفعّلة فقط. يجب أن يكون الاشتراك ساريًا، والحسابات المدعوة أو المعطلة تبقى كما هي.",
              "Access returns only for the shop's activated accounts. The subscription must still be valid, and invited or disabled accounts stay as they are."],
    reason: null,
    confirm: ["تأكيد إعادة التفعيل", "Confirm reactivation"],
    danger: false,
  },
  cancel_registration: {
    title: ["إلغاء تسجيل المحل", "Cancel shop registration"],
    message: ["سيتم إلغاء تسجيل هذا المحل ودعوة مديره، ولن يعمل أي رابط تفعيل أُرسل له. يبقى سجل المحل محفوظًا في سجل النشاط. لا يمكن التراجع عن الإلغاء.",
              "This shop registration and its manager invitation will be cancelled, and no activation link sent to the manager will work. The record is kept in the activity log. Cancelling cannot be undone."],
    reason: ["سبب الإلغاء (اختياري)", "Reason for cancelling (optional)"],
    confirm: ["تأكيد إلغاء التسجيل", "Confirm cancellation"],
    danger: true,
  },
};

/** Sets an element's text in both languages (so the language switch still works). */
function setBilingualText(element, texts) {
  element.dataset.ar = texts[0];
  element.dataset.en = texts[1];
  element.textContent = tx(texts[0], texts[1]);
}

function openShopStatusDialog(button) {
  const action = button.dataset.statusAction;
  const texts = STATUS_ACTION_TEXTS[action];
  const shop = JSON.parse(button.dataset.shop);

  shopStatusForm.reset();
  shopStatusForm.elements.shop_id.value = shop.shop_id;
  shopStatusForm.elements.action.value = action;
  setBilingualText(document.getElementById("shop-status-title"), [texts.title[0] + ": " + shop.name_ar, texts.title[1] + ": " + shop.name_en]);
  setBilingualText(document.getElementById("shop-status-shop-name"), [shop.name_ar, shop.name_en]);
  document.getElementById("shop-status-shop-cr").textContent = shop.cr_number;   // In a <bdi>: stays left-to-right in Arabic
  setBilingualText(document.getElementById("shop-status-message"), texts.message);
  document.getElementById("shop-status-reason-field").hidden = texts.reason === null;
  if (texts.reason) setBilingualText(document.getElementById("shop-status-reason-label"), texts.reason);
  const confirmButton = document.getElementById("shop-status-confirm");
  setBilingualText(confirmButton, texts.confirm);
  confirmButton.className = "button " + (texts.danger ? "button-danger" : "button-primary");

  openDialog("shop-status-dialog");
}

shopStatusForm.addEventListener("submit", function (event) {
  event.preventDefault();
  // submitForm disables the button while sending, so a double click cannot send the action twice
  const action = shopStatusForm.elements.action.value;
  submitForm(shopStatusForm, "/api/admin/change-shop-status.php", {}, function () {
    const done = { suspend: ["أُوقف المحل. لم تُحذف أي بيانات.", "The shop was suspended. No data was deleted."],
      reactivate: ["أُعيد تفعيل المحل.", "The shop was reactivated."], cancel_registration: ["أُلغي تسجيل المحل.", "The shop registration was cancelled."] }[action];
    reloadWithMessage(done[0], done[1]);
  });
});

/* Row buttons (delegation: the rows are replaced by the instant filters) */
document.addEventListener("click", function (event) {
  const button = event.target.closest("[data-action='edit-shop'], [data-action='change-shop-status'], [data-action='resend-shop-activation']");
  if (!button) return;
  if (button.dataset.action === "edit-shop") openEditShopDialog(button);
  else if (button.dataset.action === "change-shop-status") openShopStatusDialog(button);
  else resendActivation(button);
});

/* The row "more actions" menu is in admin-row-menu.js (loaded with this file). */
