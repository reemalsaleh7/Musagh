/*
 * Item page: uploading a photo as soon as one is chosen.
 */

const photoForm = document.getElementById("photo-form");

document.getElementById("photo-input")?.addEventListener("change", async function (event) {
  const file = event.target.files[0];
  if (!file) return;
  if (file.size > 3 * 1024 * 1024 || !["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
    showToast(errorMessage(file.size > 3 * 1024 * 1024 ? "FILE_TOO_LARGE" : "FILE_TYPE"), "error");
    return;
  }

  const formData = new FormData();
  formData.append("item_id", photoForm.dataset.itemId);
  formData.append("photo", file);

  const result = await postFormData("/api/inventory/upload-photo.php", formData);
  if (result.ok) {
    window.location.reload();
  } else {
    showToast(errorMessage(result.data.error), "error");
  }
});

document.getElementById("item-archive-open")?.addEventListener("click", () => document.getElementById("item-archive-dialog").showModal());
document.getElementById("item-archive-cancel")?.addEventListener("click", () => document.getElementById("item-archive-dialog").close());
