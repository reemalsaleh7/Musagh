/*
 * Item page: uploading a photo as soon as one is chosen.
 */

const photoForm = document.getElementById("photo-form");
const photoInput = document.getElementById("photo-input");
const removePhotoButton = document.getElementById("photo-remove");
let photoBusy = false;

function setPhotoBusy(busy) {
  photoBusy = busy;
  if (photoInput) photoInput.disabled = busy;
  if (removePhotoButton) removePhotoButton.disabled = busy;
}

function photoError(code) {
  const message = errorMessage(code);
  const box = document.getElementById("photo-message");
  if (box) box.textContent = message;
  showToast(message, "error");
}

photoInput?.addEventListener("change", async function (event) {
  if (photoBusy) return;
  const file = event.target.files[0];
  if (!file) return;
  if (file.size > 3 * 1024 * 1024 || !["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
    photoError(file.size > 3 * 1024 * 1024 ? "FILE_TOO_LARGE" : "FILE_TYPE");
    return;
  }

  const formData = new FormData();
  formData.append("item_id", photoForm.dataset.itemId);
  formData.append("photo", file);

  setPhotoBusy(true);
  try {
    const result = await postFormData("/api/inventory/upload-photo.php", formData);
    if (result.ok) window.location.reload();
    else photoError(result.data.error);
  } finally { setPhotoBusy(false); photoInput.value = ""; }
});

removePhotoButton?.addEventListener("click", async () => {
  if (photoBusy || !window.confirm(tx("إزالة صورة القطعة والعودة إلى الصورة الافتراضية؟", "Remove this item's photo and restore the default placeholder?"))) return;
  setPhotoBusy(true);
  try {
    const result = await postJson("/api/inventory/remove-photo.php", {
      item_id: photoForm.dataset.itemId, photo_version: removePhotoButton.dataset.photoVersion,
    });
    if (result.ok) window.location.reload();
    else photoError(result.data.error);
  } finally { setPhotoBusy(false); }
});

document.getElementById("item-archive-open")?.addEventListener("click", () => document.getElementById("item-archive-dialog").showModal());
document.getElementById("item-archive-cancel")?.addEventListener("click", () => document.getElementById("item-archive-dialog").close());

/* ---------- A sold item (manager): "Correct the item status" and "Customer return" are two separate actions ---------- */
(function () {
  const texts = {
    RETURN_WINDOW_EXPIRED: ["انتهت مدة الإرجاع (72 ساعة من البيع). إذا سُجّلت القطعة مباعة بالغلط استخدم «تصحيح حالة القطعة».", "The return period (72 hours from the sale) has ended. If the item was marked sold by mistake, use \"Correct the item status\"."],
    RETURN_PENDING: ["لهذا البيع طلب إرجاع مفتوح: قرّر فيه في الموافقات أولًا.", "This sale has an open return request: decide it in Approvals first."],
    RETURN_EXISTS: ["لهذه القطعة إرجاع معتمد أو مكتمل بالفعل.", "This item already has an approved or completed return."],
    ITEM_NOT_SOLD: ["القطعة ليست مباعة الآن.", "The item is not sold now."],
    BRANCH_INACTIVE: ["فرع القطعة موقوف. فعّل الفرع أولًا.", "The item's branch is suspended. Activate the branch first."],
    REASON_REQUIRED: ["اكتب السبب.", "Write the reason."],
    PRESENCE_NOT_CONFIRMED: ["أكّد أن القطعة موجودة فعليًا في الفرع.", "Confirm the item is physically in the branch."],
    SALE_LINKED: ["القطعة مرتبطة ببيع: أعد فتح الصفحة لترى الفاتورة ومسار التصحيح.", "The item is linked to a sale: reload the page to see the invoice and the correction path."],
    SALE_CHANGED: ["تغيّر وضع بيع القطعة. أعد فتح الصفحة.", "The item's sale changed. Reload the page."],
    NO_SALE_LINKED: ["لا يوجد بيع مرتبط بهذه القطعة: استخدم «تصحيح حالة القطعة».", "No sale is linked to this item: use \"Correct the item status\"."],
    VOID_UNAVAILABLE: ["إلغاء تسجيل بيع غير مفعّل بعد على هذا الخادم.", "Cancelling a sale record is not enabled on this server yet."],
  };
  const say = function (box, code) { box.textContent = texts[code] ? tx(texts[code][0], texts[code][1]) : errorMessage(code); };
  function wire(openId, dialogId, cancelId, form, send) {
    const open = document.getElementById(openId), dialog = document.getElementById(dialogId);
    if (!open || !dialog || !form) return;
    open.addEventListener("click", function () { dialog.showModal(); });
    document.getElementById(cancelId).addEventListener("click", function () { dialog.close(); });
    form.addEventListener("submit", async function (event) {
      event.preventDefault();
      const submit = form.querySelector("button[type=submit]");
      submit.disabled = true;
      const done = await send();
      submit.disabled = false;
      if (done) window.location.reload();
    });
  }

  // Correct the item status: no sale -> available; a sale -> its record is cancelled (never a refund)
  const correct = document.getElementById("item-correct-form");
  wire("item-correct-open", "item-correct-dialog", "item-correct-cancel", correct, async function () {
    const box = correct.querySelector("[data-correct-error]");
    const body = { item_id: Number(correct.dataset.itemId), reason: correct.elements.reason.value.trim(), confirmed_present: correct.elements.confirmed_present.checked };
    if (correct.dataset.saleLine) body.sale_line_id = Number(correct.dataset.saleLine);
    const result = await postJson("/api/approvals/correct-item-status.php", body);
    if (!result.ok) { say(box, result.data && result.data.error); return false; }
    showToast(result.data.sale_cancelled
      ? tx("أُلغي تسجيل البيع " + result.data.invoice_no + " وعادت القطعة «متاحة».", "Sale " + result.data.invoice_no + " was cancelled and the item is available again.")
      : tx("صُحّحت حالة القطعة: «متاحة».", "The item status was corrected: available."), "success");
    return true;
  });

  // Customer return: an approved return; the branch completes the refund
  const ret = document.getElementById("item-return-form");
  wire("item-return-open", "item-return-dialog", "item-return-cancel", ret, async function () {
    const box = ret.querySelector("[data-return-error]");
    const result = await postJson("/api/approvals/return-to-stock.php", { item_id: Number(ret.dataset.itemId), reason: ret.elements.reason.value.trim() });
    if (!result.ok) { say(box, result.data && result.data.error); return false; }
    showToast(tx("اعتُمد الإرجاع. يُكمل الفرع رد المبلغ ويتحقق من القطعة.", "The return is approved. The branch completes the refund and checks the item."), "success");
    return true;
  });
})();
