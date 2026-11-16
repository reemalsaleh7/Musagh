/*
 * Subscriptions & Renewals page (platform administrator).
 *
 *  - The status filter applies as soon as it changes.
 *  - Renew dialog, in three steps:
 *      edit     choose the plan and the new period; "Review renewal" asks the server to CHECK it (nothing saved)
 *      confirm  read the summary; "Confirm renewal" saves it
 *      done     success message. The shop's table row (and its History) is replaced with the updated row
 *               sent back by the server, so the change is visible at once and stays after refreshing.
 *    Each opening of the dialog gets a random renewal key. If the same request reaches the server twice
 *    (double click, slow network), the server sees the same key and creates only one subscription.
 *    The submit button is disabled while a request is running.
 *  - History dialog: every subscription period of the shop, oldest first.
 */

const renewForm = document.getElementById("renew-form");
const renewSubmit = document.getElementById("renew-submit");
const PLAN_NAMES = JSON.parse(document.getElementById("plan-names").textContent);
let renewShop = null;        // The shop whose dialog is open (from the button's data-shop)
let renewKey = "";           // Random key for this renewal (see above)
let renewStep = "edit";      // "edit", "confirm" or "done"
let renewRequestRunning = false;

/* ---------- Filters ---------- */

document.querySelector("#renewal-filters select[name='status']").addEventListener("change", function () {
  document.getElementById("renewal-filters").submit();
});

/* ---------- Small helpers ---------- */

function planName(plan) {
  const names = PLAN_NAMES[plan] || [plan, plan];
  return tx(names[0], names[1]);
}

/** A random key. crypto.randomUUID needs a secure page (https or localhost); otherwise random bytes are used. */
function newRenewalKey() {
  if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
  const bytes = new Uint8Array(16);
  crypto.getRandomValues(bytes);
  return Array.from(bytes, function (b) { return b.toString(16).padStart(2, "0"); }).join("");
}

/** End date of a period of N months from start (same rule as the server): 2027-01-15 + 12 months -> 2028-01-14 */
function periodEndForMonths(start, months) {
  const date = new Date(start + "T00:00:00Z");
  date.setUTCMonth(date.getUTCMonth() + months);
  date.setUTCDate(date.getUTCDate() - 1);
  return date.toISOString().slice(0, 10);
}

function setText(id, text) {
  document.getElementById(id).textContent = text;
}

/* ---------- Renew dialog ---------- */

const SUBMIT_TEXTS = {
  edit: ["مراجعة التجديد", "Review renewal"],
  confirm: ["تأكيد التجديد", "Confirm renewal"],
};

function showRenewStep(step) {
  renewStep = step;
  ["edit", "confirm", "done"].forEach(function (name) {
    document.getElementById("renew-step-" + name).hidden = name !== step;
  });
  document.getElementById("renew-back").hidden = step !== "confirm";
  renewSubmit.hidden = step === "done";
  if (SUBMIT_TEXTS[step]) {
    renewSubmit.dataset.ar = SUBMIT_TEXTS[step][0];
    renewSubmit.dataset.en = SUBMIT_TEXTS[step][1];
    renewSubmit.textContent = tx(SUBMIT_TEXTS[step][0], SUBMIT_TEXTS[step][1]);
  }
  // After saving, "Cancel" becomes "Close"
  const cancel = document.getElementById("renew-cancel");
  cancel.dataset.ar = step === "done" ? "إغلاق" : "إلغاء";
  cancel.dataset.en = step === "done" ? "Close" : "Cancel";
  cancel.textContent = tx(cancel.dataset.ar, cancel.dataset.en);
}

/** Shows an error inside the dialog (and as a toast), or hides it when message is empty. */
function showRenewError(message) {
  document.getElementById("renew-error").hidden = !message;
  setText("renew-error-text", message || "");
  if (message) showToast(message, "error", "renew");
}

function openRenewDialog(button) {
  renewShop = JSON.parse(button.dataset.shop);
  renewKey = newRenewalKey();
  renewRequestRunning = false;
  renewSubmit.disabled = false;

  setText("renew-shop-name", tx(renewShop.name_ar, renewShop.name_en));
  setText("renew-shop-cr", renewShop.cr_number);
  setText("renew-current-plan", renewShop.period_start ? planName(renewShop.plan) : "—");
  setText("renew-current-period", renewShop.period_start ? renewShop.period_start + " → " + renewShop.period_end : "—");
  setText("renew-covered-until", renewShop.covered_until || "—");
  setText("renew-current-status", t("sub." + renewShop.status));
  const last = renewShop.last_renewal;
  setText("renew-last-renewal", last
    ? tx("أُضيف في ", "Added on ") + last.created_at + " (" + last.start_date + " → " + last.end_date + ")"
    : "—");

  renewForm.elements.shop_id.value = renewShop.shop_id;
  renewForm.elements.plan.value = renewShop.plan;
  renewForm.elements.months.value = "12";
  renewForm.elements.start_date.value = renewShop.renewal_start;
  renewForm.elements.start_date.min = renewShop.today;
  renewForm.elements.end_date.value = renewShop.renewal_end;

  showRenewError("");
  showRenewStep("edit");
  openDialog("renew-dialog");
}

/** Changing the duration or the start date recalculates the end date. */
function updateEndDate() {
  const months = parseInt(renewForm.elements.months.value, 10);
  const start = renewForm.elements.start_date.value;
  if (months && start) renewForm.elements.end_date.value = periodEndForMonths(start, months);
}

renewForm.elements.months.addEventListener("change", updateEndDate);
renewForm.elements.start_date.addEventListener("change", updateEndDate);
// Typing an end date by hand means a custom duration
renewForm.elements.end_date.addEventListener("input", function () { renewForm.elements.months.value = ""; });

function readRenewal(confirm) {
  return {
    shop_id: renewShop.shop_id,
    plan: renewForm.elements.plan.value,
    start_date: renewForm.elements.start_date.value,
    end_date: renewForm.elements.end_date.value,
    renewal_key: renewKey,
    confirm: confirm,
  };
}

/** Step edit -> confirm: shows what will be saved. */
function showConfirmation(data) {
  const sub = data.subscription;
  setText("renew-confirm-plan", planName(sub.plan));
  setText("renew-confirm-period", sub.start_date + " → " + sub.end_date);
  setText("renew-confirm-days", String(data.days));
  document.getElementById("renew-confirm-future").hidden = sub.start_date <= renewShop.today;
  document.getElementById("renew-confirm-suspended").hidden = renewShop.shop_status !== "suspended";
  showRenewStep("confirm");
}

/** Step confirm -> done: replaces the table row with the updated one from the server. */
function showSaved(data) {
  const sub = data.subscription;
  setText("renew-done-period", sub.start_date + " → " + sub.end_date);
  setText("renew-done-covered", data.covered_until || "—");
  const oldRow = document.querySelector("tr[data-shop-row='" + renewShop.shop_id + "']");
  if (oldRow && data.row_html) {
    oldRow.outerHTML = data.row_html;   // Server-rendered row: the same HTML as after a page refresh
  }
  showRenewStep("done");
  showToast(data.duplicate
    ? tx("هذا التجديد محفوظ مسبقًا، ولم يُكرَّر.", "This renewal was already saved; it was not added twice.")
    : tx("تم حفظ التجديد.", "The renewal was saved."), "success", "renew");
}

renewForm.addEventListener("submit", async function (event) {
  event.preventDefault();
  if (renewRequestRunning || renewStep === "done") return;   // Never send twice
  renewRequestRunning = true;
  renewSubmit.disabled = true;
  showRenewError("");

  const isConfirming = renewStep === "confirm";
  const result = await postJson("/api/admin/renew-subscription.php", readRenewal(isConfirming));
  renewRequestRunning = false;
  renewSubmit.disabled = false;

  if (!result.ok) {
    if (result.data.fields) {
      showRenewStep("edit");
      showFieldErrors(renewForm, result.data.fields);
    }
    showRenewError(errorMessage(result.data.error));
    return;
  }
  clearFieldErrors(renewForm);
  if (isConfirming) {
    showSaved(result.data);
  } else {
    showConfirmation(result.data);
  }
});

document.getElementById("renew-back").addEventListener("click", function () {
  showRenewError("");
  showRenewStep("edit");
});

/* ---------- History dialog ---------- */

function addCell(row, text, className) {
  const cell = document.createElement("td");
  cell.textContent = text;   // textContent: names are shown as text, never run as HTML
  if (className) cell.className = className;
  row.appendChild(cell);
}

function openHistoryDialog(button) {
  const shop = JSON.parse(button.dataset.shop);
  setText("history-shop-name", tx(shop.name_ar, shop.name_en));
  setText("history-shop-cr", shop.cr_number);
  const body = document.getElementById("history-rows");
  body.innerHTML = "";
  if (shop.history.length === 0) {
    const row = document.createElement("tr");
    addCell(row, tx("لا توجد اشتراكات", "No subscriptions"));
    row.cells[0].colSpan = 5;
    body.appendChild(row);
  }
  shop.history.forEach(function (period) {
    const row = document.createElement("tr");
    addCell(row, planName(period.plan));
    addCell(row, period.start_date + " → " + period.end_date, "ltr nowrap");
    addCell(row, period.source === "renewal" ? tx("تجديد", "Renewal") : tx("تسجيل المحل", "Registration"));
    addCell(row, period.created_at, "ltr nowrap");
    addCell(row, tx(period.created_by_ar, period.created_by_en) || "—");
    body.appendChild(row);
  });
  openDialog("history-dialog");
}

/* ---------- Buttons (also inside rows replaced after a renewal) ---------- */

document.addEventListener("click", function (event) {
  const button = event.target.closest("[data-action='renew-subscription'], [data-action='subscription-history']");
  if (!button) return;
  if (button.dataset.action === "renew-subscription") {
    openRenewDialog(button);
  } else {
    openHistoryDialog(button);
  }
});
