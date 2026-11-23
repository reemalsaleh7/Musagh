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
