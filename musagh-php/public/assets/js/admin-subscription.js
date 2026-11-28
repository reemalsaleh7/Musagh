/*
 * Administrator: one shop's subscription (admin-subscription.php).
 *  - Tabs (arrow keys move between tabs, as in the WAI-ARIA tabs pattern).
 *  - New subscription / renewal ("Renew" or #renew opens it), in three steps: 1 plan & duration; 2 "Preview" asks the
 *    server for the exact dates and price (nothing saved); 3 "Confirm" sends the same values with a request key made
 *    once per preview, so a double click or a retry saves once. Any change to the values goes back to step 1.
 *  - Cancel subscription and Suspend / Reactivate open from the header menu as confirmation dialogs.
 *  - Payments, reversals / refunds, voiding, cancellation, suspension / reactivation: each button is disabled while
 *    its request runs; the server checks everything again. Messages: green = done, amber = check, red = refused.
 */

const BILLING_API = "/api/admin/subscription-billing.php";

function requestKey() {
  const bytes = new Uint8Array(16);
  crypto.getRandomValues(bytes);
  return Array.from(bytes, b => b.toString(16).padStart(2, "0")).join("");
}

function money(fils) {
  return (Number(fils) / 1000).toFixed(3).replace(/\B(?=(\d{3})+(?!\d))/g, ",") + " " + tx("د.ب", "BHD");
}

/** A date kept left-to-right inside Arabic text (otherwise 2026-12-10 can show as 10-12-2026). */
function d(date) {
  return "\u2066" + date + "\u2069";
}

/** Message under a form, with a meaning colour (success, warning, error) and text. */
function say(id, tone, ar, en) {
  const element = document.getElementById(id);
  element.dataset.tone = tone || "";
  element.textContent = ar || en ? tx(ar, en) : "";
}

function explain(result) {
  const code = result.data.error || "NETWORK";
  const fields = result.data.fields || {};
  const extra = {
    PLAN_BELOW_USAGE: (fields.problems || []).map(p => tx((p.kind === "branches" ? "الفروع النشطة " : "المستخدمون ") + p.usage + " والحد " + p.limit,
      (p.kind === "branches" ? "active branches " : "users ") + p.usage + ", limit " + p.limit)).join(" · "),
    OVERPAYMENT: fields.balance_fils !== undefined ? tx("الرصيد المتبقي ", "Remaining balance ") + money(fields.balance_fils) : "",
  }[code] || "";
  return errorMessage(code) + (extra ? " — " + extra : "");
}

async function send(form, operation, values, messageId) {
  const button = form.querySelector("[type=submit]") || form.querySelector("button");
  if (form.dataset.busy === "1") return null;   // No second request while the first one runs
  form.dataset.busy = "1";
  form.querySelectorAll("button").forEach(b => { b.disabled = true; });
  clearFieldErrors(form);   // Errors of an earlier attempt must not stay on screen
  say(messageId, "pending", "جارٍ الإرسال…", "Sending…");
  try {
    const result = await postJson(BILLING_API, Object.assign({ operation: operation }, values));
    if (!result.ok) {
      if (result.data.fields) showFieldErrors(form, result.data.fields);
      say(messageId, "error", explain(result), explain(result));
      return null;
    }
    clearFieldErrors(form);
    return result.data;
  } finally {
    form.dataset.busy = "0";
    form.querySelectorAll("button").forEach(b => { b.disabled = false; });
    if (button) button.blur();
  }
}

/* ---------- Tabs ---------- */
const tabs = Array.from(document.querySelectorAll("[role=tab]"));
function showTab(tab, focus) {
  tabs.forEach(other => {
    const selected = other === tab;
    other.setAttribute("aria-selected", selected ? "true" : "false");
    other.tabIndex = selected ? 0 : -1;
    document.getElementById(other.getAttribute("aria-controls")).hidden = !selected;
  });
  if (focus) tab.focus();
  try { history.replaceState(null, "", "#" + tab.dataset.tab); } catch {}
}
tabs.forEach((tab, index) => {
  tab.addEventListener("click", () => showTab(tab, false));
  tab.addEventListener("keydown", event => {
    const step = { ArrowRight: 1, ArrowLeft: -1, Home: -index, End: tabs.length - 1 - index }[event.key];
    if (step === undefined) return;
    event.preventDefault();
    const rtl = document.documentElement.dir === "rtl" && (event.key === "ArrowRight" || event.key === "ArrowLeft");
    showTab(tabs[(index + (rtl ? -step : step) + tabs.length) % tabs.length], true);
  });
});
function showTabFromAddress() {
  const tab = tabs.find(item => "#" + item.dataset.tab === window.location.hash);
  if (tab) showTab(tab, false);
}
showTabFromAddress();
window.addEventListener("hashchange", showTabFromAddress);   // A link to #billing on the same page opens that tab

/* ---------- Overview sections: each opens on its own (a heading button with aria-expanded; Enter / Space work natively) ---------- */
document.querySelectorAll(".sub-section-toggle").forEach(button => button.addEventListener("click", () => {
  const open = button.getAttribute("aria-expanded") !== "true";
  button.setAttribute("aria-expanded", open ? "true" : "false");
  document.getElementById(button.getAttribute("aria-controls")).hidden = !open;
}));

/* ---------- New subscription / renewal ---------- */
const periodForm = document.getElementById("period-form");
const shopId = Number(periodForm.dataset.shopId);
const preview = document.getElementById("pf-result");
const confirmButton = document.getElementById("pf-confirm");
const renewSection = document.getElementById("panel-actions");
const previewButton = document.getElementById("pf-preview");
const nextButton = document.getElementById("pf-next");
const backButton = document.getElementById("pf-back");
let previewed = null;   // { values, key, quote } of the preview on screen
let renewAt = 1;

function renewStep(n) {
  renewAt = n;
  periodForm.querySelectorAll("[data-renew-step]").forEach(el => { el.hidden = Number(el.dataset.renewStep) !== n; });
  periodForm.querySelectorAll("[data-renew-tab]").forEach(li => {
    const k = Number(li.dataset.renewTab);
    if (k === n) li.setAttribute("aria-current", "step"); else li.removeAttribute("aria-current");
    li.classList.toggle("is-done", k < n);
  });
  previewButton.hidden = n !== 1;
  nextButton.hidden = n !== 2;
  confirmButton.hidden = n !== 3;
  backButton.hidden = n === 1;
  if (n === 2) preview.hidden = false;
}
function openRenew(focus) {
  renewSection.hidden = false;
  renewStep(previewed ? renewAt : 1);
  renewSection.scrollIntoView({ block: "start", behavior: window.matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth" });
  if (focus) document.getElementById("renew-title").focus({ preventScroll: true });
}
document.querySelectorAll("[data-action=open-renew]").forEach(b => b.addEventListener("click", () => { openRenew(true); try { history.replaceState(null, "", "#renew"); } catch {} }));
periodForm.querySelector("[data-action=close-renew]").addEventListener("click", () => {
  renewSection.hidden = true;
  try { history.replaceState(null, "", window.location.pathname + window.location.search); } catch {}
  const opener = document.querySelector("[data-action=open-renew]");
  if (opener) opener.focus();
});
if (window.location.hash === "#renew") openRenew(true);
window.addEventListener("hashchange", () => { if (window.location.hash === "#renew") openRenew(true); });
backButton.addEventListener("click", () => renewStep(renewAt - 1));
nextButton.addEventListener("click", () => {
  if (!previewed) { renewStep(1); return; }
  const q = previewed.quote;
  const text = q.complimentary
    ? tx("ستُنشأ فترة مجانية من " + d(q.start_date) + " إلى " + d(q.end_date) + " بدون فاتورة. لا يمكن التراجع إلا بإلغاء الاشتراك.",
         "A free period from " + q.start_date + " to " + q.end_date + " will be created, without an invoice. It can only be undone by cancelling the subscription.")
    : tx("ستُنشأ فترة من " + d(q.start_date) + " إلى " + d(q.end_date) + " وتصدر فاتورة بمبلغ " + money(q.total_fils) + " مستحقة في " + d(q.due_date) + ". لا تُسجَّل أي دفعة.",
         "A period from " + q.start_date + " to " + q.end_date + " will be created and an invoice of " + money(q.total_fils) + " due " + q.due_date + " will be issued. No payment is recorded.");
  document.getElementById("pf-confirm-text").textContent = text;
  renewStep(3);
  confirmButton.focus();
});

function periodValues() {
  const values = readForm(periodForm);
  values.shop_id = shopId;
  values.plan_version_id = Number(values.plan_version_id);
  if (!values.complimentary) { delete values.complimentary_reason; delete values.complimentary_confirm; }
  return values;
}
// The free-period details appear only when the box is ticked (it is never the default)
periodForm.querySelector("[name=complimentary]").addEventListener("change", event => {
  periodForm.querySelector(".complimentary-details").hidden = !event.target.checked;
});
function line(label, value) {
  const row = document.createElement("div");
  const dt = document.createElement("dt"); dt.textContent = label;
  const dd = document.createElement("dd"); dd.textContent = value;
  row.append(dt, dd);
  return row;
}
function showPreview(quote) {
  const list = document.createElement("dl");
  list.className = "details-list";
  const cycle = quote.billing_cycle === "monthly" ? tx("شهري", "monthly") : tx("سنوي", "annual");
  if (quote.complimentary) {
    list.append(
      line(tx("الباقة", "Plan"), tx(quote.plan.name_ar, quote.plan.name_en) + " (v" + quote.plan.version + ")"),
      line(tx("المدة", "Duration"), quote.cycles + " × " + cycle + " = " + quote.months + tx(" شهر · ", " months · ") + quote.days + tx(" يومًا", " days")),
      line(tx("التاريخ", "Dates"), d(quote.start_date + " → " + quote.end_date)),
      line(tx("السعر", "Price"), tx("مجاني: لا تُصدر فاتورة", "Free: no invoice is issued")),
      line(tx("السبب", "Reason"), quote.complimentary_reason),
    );
    preview.replaceChildren(list);
    preview.hidden = false;
    return;
  }
  list.append(
    line(tx("الباقة", "Plan"), tx(quote.plan.name_ar, quote.plan.name_en) + " (v" + quote.plan.version + ")" + (quote.plan_change ? tx(" · تغيير باقة يبدأ مع الفترة الجديدة", " · plan change starting with the new period") : "")),
    line(tx("المدة", "Duration"), quote.cycles + " × " + cycle + " = " + quote.months + tx(" شهر · ", " months · ") + quote.days + tx(" يومًا", " days")),
    line(tx("التاريخ", "Dates"), d(quote.start_date + " → " + quote.end_date)),
    line(tx("التغطية الحالية", "Current coverage"), quote.current_coverage_end
      ? tx("حتى " + d(quote.current_coverage_end) + " (تبقى " + quote.remaining_days_kept + " يومًا محفوظة)", "until " + d(quote.current_coverage_end) + " (" + quote.remaining_days_kept + " remaining days kept)")
      : tx("لا تغطية حالية: يبدأ الاشتراك في التاريخ أعلاه", "No current coverage: the subscription starts on the date above")),
    line(tx("سعر القائمة", "List price"), quote.cycles + " × " + money(quote.unit_price_fils) + " = " + money(quote.list_price_fils)),
    line(tx("الخصم", "Discount"), quote.discount_fils > 0 ? money(quote.discount_fils) + " · " + quote.discount_reason : "—"),
    line(tx("بعد الخصم", "After discount"), money(quote.subtotal_fils)),
    line(tx("الضريبة", "Tax"), quote.tax_mode === "vat" ? (quote.tax_rate_bp / 100) + "% · " + money(quote.tax_fils) : tx("بدون ضريبة (حسب الإعدادات)", "No tax (as configured)")),
    line(tx("الإجمالي", "Total"), money(quote.total_fils)),
    line(tx("الإصدار والاستحقاق", "Issued / due"), d(quote.issue_date) + " / " + d(quote.due_date)),
    line(tx("الدفع والوصول", "Payment and access"), {
      nothing_to_pay: tx("لا يوجد مبلغ مستحق.", "Nothing to pay."),
      payment_not_enforced: tx("الفاتورة تُصدر غير مدفوعة. سياسة الوصول لا تقيّد الدفع حاليًا (تنبيهات فقط).", "The invoice is issued unpaid. The access policy does not restrict for payment now (warnings only)."),
      access_requires_payment_by_due_date: tx("الفاتورة تُصدر غير مدفوعة. إن لم تُدفع حتى تاريخ الاستحقاق وفترة السماح يُقيَّد الوصول.", "The invoice is issued unpaid. If it is not paid by the due date and grace days, access is restricted."),
    }[quote.access_note]),
  );
  preview.replaceChildren(list);
  preview.hidden = false;
}
periodForm.addEventListener("input", () => {   // Any change: the preview on screen no longer applies
  previewed = null;
  preview.hidden = true;
  say("pf-message", "", "", "");
  if (renewAt !== 1) renewStep(1);
});
periodForm.addEventListener("submit", async event => {
  event.preventDefault();
  const values = periodValues();
  const data = await send(periodForm, "period_preview", values, "pf-message");
  if (!data) { preview.hidden = true; renewStep(1); return; }
  showPreview(data.quote);
  previewed = { values: values, key: requestKey(), quote: data.quote };
  say("pf-message", "", "", "");
  renewStep(2);
  nextButton.focus();
});
confirmButton.addEventListener("click", async () => {
  if (!previewed || confirmButton.disabled) return;
  confirmButton.disabled = true;
  const data = await send(periodForm, "period_create", Object.assign({}, previewed.values, { request_key: previewed.key }), "pf-message");
  confirmButton.disabled = false;
  if (!data) return;
  confirmButton.hidden = true;
  backButton.hidden = true;
  if (data.invoice_number) say("pf-message", "success", "تم الحفظ وأُصدرت الفاتورة " + data.invoice_number + ".", "Saved; invoice " + data.invoice_number + " issued.");
  else say("pf-message", "success", "تم الحفظ: فترة مجانية بدون فاتورة.", "Saved: free period without an invoice.");
  setTimeout(() => window.location.reload(), 900);
});

/* ---------- Payments ---------- */
const paymentForm = document.getElementById("payment-form");
let paymentKey = null;
document.querySelectorAll("[data-action=record-payment]").forEach(button => button.addEventListener("click", () => {
  paymentForm.reset();
  paymentForm.dataset.invoice = button.dataset.invoice;
  paymentKey = requestKey();   // One key per opening of the dialog
  document.getElementById("payment-for").textContent = tx("الفاتورة ", "Invoice ") + button.dataset.number + " · " + tx("الرصيد ", "balance ") + button.dataset.balance;
  document.getElementById("pay-amount").value = button.dataset.balance;
  say("payment-message", "", "", "");
  openDialog("payment-dialog");
}));
paymentForm.addEventListener("submit", async event => {
  event.preventDefault();
  const values = readForm(paymentForm);
  const data = await send(paymentForm, "payment_record", Object.assign(values, { invoice_id: Number(paymentForm.dataset.invoice), request_key: paymentKey }), "payment-message");
  if (!data) return;
  say("payment-message", "success", "سُجلت الدفعة، الإيصال " + data.document_number + ".", "Payment recorded, receipt " + data.document_number + ".");
  setTimeout(() => window.location.reload(), 900);
});

const reverseForm = document.getElementById("reverse-form");
let reverseKey = null;
document.querySelectorAll("[data-action=reverse-payment]").forEach(button => button.addEventListener("click", () => {
  reverseForm.reset();
  reverseForm.dataset.payment = button.dataset.payment;
  reverseKey = requestKey();
  document.getElementById("reverse-for").textContent = tx("الدفعة ", "Payment ") + button.dataset.number + " · " + tx("المتبقي منها ", "left of it ") + button.dataset.left;
  document.getElementById("rev-amount").value = button.dataset.left;
  say("reverse-message", "", "", "");
  openDialog("reverse-dialog");
}));
reverseForm.addEventListener("submit", async event => {
  event.preventDefault();
  const values = readForm(reverseForm);
  values.kind = reverseForm.querySelector("[name=kind]:checked").value;
  const data = await send(reverseForm, "payment_reverse", Object.assign(values, { payment_id: Number(reverseForm.dataset.payment), request_key: reverseKey }), "reverse-message");
  if (!data) return;
  say("reverse-message", "success", "سُجل القيد " + data.document_number + " مرتبطًا بالدفعة.", "Entry " + data.document_number + " recorded, linked to the payment.");
  setTimeout(() => window.location.reload(), 900);
});

const voidForm = document.getElementById("void-form");
document.querySelectorAll("[data-action=void-invoice]").forEach(button => button.addEventListener("click", () => {
  voidForm.reset();
  voidForm.dataset.invoice = button.dataset.invoice;
  document.getElementById("void-for").textContent = tx("الفاتورة ", "Invoice ") + button.dataset.number;
  say("void-message", "", "", "");
  openDialog("void-dialog");
}));
voidForm.addEventListener("submit", async event => {
  event.preventDefault();
  const data = await send(voidForm, "invoice_void", Object.assign(readForm(voidForm), { invoice_id: Number(voidForm.dataset.invoice) }), "void-message");
  if (!data) return;
  say("void-message", "success", "أُلغيت الفاتورة (تبقى في السجل).", "Invoice voided (it stays in the records).");
  setTimeout(() => window.location.reload(), 900);
});

/* ---------- Cancellation, suspension ---------- */
const cancelForm = document.getElementById("cancel-form");
cancelForm.addEventListener("submit", async event => {
  event.preventDefault();
  const values = readForm(cancelForm);   // the dialog itself is the confirmation (it names the shop and explains the effect)
  const data = await send(cancelForm, "subscription_cancel", Object.assign(values, { shop_id: shopId }), "cf-message");
  if (!data) return;
  say("cf-message", "success", "أُلغي الاشتراك. آخر يوم مشمول: " + d(data.effective_date) + ".", "Subscription cancelled. Last covered day: " + data.effective_date + ".");
  setTimeout(() => window.location.reload(), 1200);
});

const statusForm = document.getElementById("status-form");
statusForm.addEventListener("submit", async event => {
  event.preventDefault();
  const action = event.submitter ? event.submitter.dataset.statusAction : statusForm.querySelector("[data-status-action]").dataset.statusAction;
  const reason = statusForm.elements.reason.value.trim();
  if (!reason) { showFieldErrors(statusForm, { reason: "required" }); return; }
  if (statusForm.dataset.busy === "1") return;
  statusForm.dataset.busy = "1";
  say("sf-message", "pending", "جارٍ الإرسال…", "Sending…");
  const result = await postJson("/api/admin/change-shop-status.php", { shop_id: shopId, action: action, reason: reason });
  statusForm.dataset.busy = "0";
  if (!result.ok) { say("sf-message", "error", errorMessage(result.data.error), errorMessage(result.data.error)); return; }
  say("sf-message", "success", "تم.", "Done.");
  setTimeout(() => window.location.reload(), 900);
});

document.querySelectorAll("[data-action=close-dialog]").forEach(button => button.addEventListener("click", () => closeDialog(button)));

/* Header menu: the cancellation and status dialogs */
document.querySelectorAll("[data-action=open-cancel]").forEach(b => b.addEventListener("click", () => { cancelForm.reset(); say("cf-message", "", "", ""); openDialog("cancel-dialog"); }));
document.querySelectorAll("[data-action=open-status]").forEach(b => b.addEventListener("click", () => { statusForm.reset(); say("sf-message", "", "", ""); openDialog("status-dialog"); }));
