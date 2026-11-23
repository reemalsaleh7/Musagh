/* Private, content-bound retry keys; the server validates the actual image again. */
const screenshotForm = document.getElementById("support-screenshot-form");
screenshotForm?.addEventListener("submit", async event => {
  event.preventDefault();
  const button = screenshotForm.querySelector("[type=submit]");
  if (button.disabled) return;
  const file = screenshotForm.elements.screenshot.files[0];
  if (!file || file.size < 1 || file.size > 3 * 1024 * 1024 || !["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
    showToast(errorMessage(!file ? "FILE_MISSING" : file.size > 3 * 1024 * 1024 ? "FILE_TOO_LARGE" : "FILE_TYPE"), "error");
    return;
  }
  button.disabled = true;
  try {
    // Localhost supports SubtleCrypto. No content is sent to any third-party service.
    const digest = Array.from(new Uint8Array(await crypto.subtle.digest("SHA-256", await file.arrayBuffer())), b => b.toString(16).padStart(2, "0")).join("");
    const data = { operation: "support_attachment", ticket_id: screenshotForm.dataset.ticketId, file_hash: digest };
    const pending = employeePending(data);
    const body = new FormData();
    body.append("ticket_id", data.ticket_id);
    body.append("idempotency_key", pending.key);
    body.append("screenshot", file);
    const result = await postFormData("/api/support/upload-screenshot.php", body);
    if (result.ok) {
      employeeClearPending(data);
      window.location.reload();
    } else showToast(errorMessage(result.data.error), "error");
  } catch {
    showToast(errorMessage("NETWORK"), "error");
  } finally { button.disabled = false; }
});
