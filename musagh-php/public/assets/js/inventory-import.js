/*
 * Import page: sends the chosen file to the server, which reads and checks it (nothing is saved),
 * then shows the rows in the review table with any errors highlighted.
 * Type names such as "Ring", "ring" or "خاتم" arrive already turned into the type key by the server.
 */

const importForm = document.getElementById("import-form");

importForm.addEventListener("submit", async function (event) {
  event.preventDefault();
  const fileInput = document.getElementById("import-file");
  if (fileInput.files.length === 0) {
    showToast(errorMessage("FILE_MISSING"), "error", "review-check");
    return;
  }
  const file = fileInput.files[0];
  if (file.size > 2 * 1024 * 1024 || !/\.(csv|xlsx)$/i.test(file.name)) {
    showToast(errorMessage(file.size > 2 * 1024 * 1024 ? "FILE_TOO_LARGE" : "FILE_TYPE"), "error", "review-check");
    return;
  }
  const button = importForm.querySelector("[type='submit']");
  if (button.disabled) return;   // Already reading (double click)

  const formData = new FormData();
  formData.append("file", fileInput.files[0]);
  button.disabled = true;
  const result = await postFormData("/api/inventory/read-import-file.php", formData);
  button.disabled = false;

  if (!result.ok) {
    showToast(errorMessage(result.data.error), "error", "review-check");
    return;
  }
  clearReviewRows();
  result.data.rows.forEach(function (row) { addReviewRow(row); });
  const errorCount = showRowMessages(result.data.row_errors, result.data.row_warnings);
  showToast(errorCount === 0
    ? tx("تمت قراءة " + result.data.rows.length + " قطعة بدون أخطاء", result.data.rows.length + " items read with no errors")
    : tx("تمت قراءة الملف. صحّح الصفوف المظللة قبل الحفظ.", "File read. Fix the highlighted rows before saving."),
    errorCount === 0 ? "success" : "error", "review-check");
});
