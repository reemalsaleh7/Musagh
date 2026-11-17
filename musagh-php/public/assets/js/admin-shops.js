/*
 * Shops page (platform administrator): opens the "Register shop" form and sends it to the server.
 */

const registerShopForm = document.getElementById("register-shop-form");

function todayAsInputValue() {
  return new Date().toISOString().slice(0, 10);
}

function oneYearFromToday() {
  const date = new Date();
  date.setFullYear(date.getFullYear() + 1);
  return date.toISOString().slice(0, 10);
}

function openRegisterShopDialog() {
  registerShopForm.reset();
  registerShopForm.elements.start_date.value = todayAsInputValue();
  registerShopForm.elements.end_date.value = oneYearFromToday();
  openDialog("register-shop-dialog");
}

registerShopForm.addEventListener("submit", function (event) {
  event.preventDefault();
  submitForm(registerShopForm, "/api/admin/register-shop.php", {}, function (data) {
    document.getElementById("register-shop-dialog").close();
    showActivationResult(data.development_activation_link);
  });
});

document.querySelectorAll("[data-action='open-register-shop']").forEach(function (button) {
  button.addEventListener("click", openRegisterShopDialog);
});

/* ---------- Edit shop details ---------- */

const editShopForm = document.getElementById("edit-shop-form");

function openEditShopDialog(button) {
  fillForm(editShopForm, JSON.parse(button.dataset.shop));
  openDialog("edit-shop-dialog");
}

editShopForm.addEventListener("submit", function (event) {
  event.preventDefault();
  submitForm(editShopForm, "/api/admin/update-shop.php", {}, function () {
    window.location.reload();
  });
});

document.querySelectorAll("[data-action='edit-shop']").forEach(function (button) {
  button.addEventListener("click", function () { openEditShopDialog(button); });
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
  setBilingualText(document.getElementById("shop-status-title"), texts.title);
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
  submitForm(shopStatusForm, "/api/admin/change-shop-status.php", {}, function () {
    window.location.reload();
  });
});

document.querySelectorAll("[data-action='change-shop-status']").forEach(function (button) {
  button.addEventListener("click", function () { openShopStatusDialog(button); });
});
