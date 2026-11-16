/*
 * Support ticket page (platform administrator): send a reply, change the status.
 * The server checks everything. On success the page reloads with ?saved=... so the new message
 * or status and a success note are shown. On failure the error is shown under the field and as a toast.
 * Each button is disabled while its request runs, so a double click cannot send twice.
 */

/** Sends one of the two forms; reloads the page with ?saved=<kind> on success. */
async function sendTicketForm(form, url, kind) {
  const button = form.querySelector("[type='submit']");
  if (button.disabled) return;
  button.disabled = true;
  clearFieldErrors(form);

  const values = readForm(form);
  values.ticket_id = form.dataset.ticketId;
  const result = await postJson(url, values);

  if (result.ok) {
    // Keep the button disabled: the page reloads to show the change
    window.location.href = "/admin-ticket.php?id=" + form.dataset.ticketId + "&saved=" + kind;
    return;
  }
  button.disabled = false;
  if (result.data.fields) showFieldErrors(form, result.data.fields);
  showToast(errorMessage(result.data.error), "error", "ticket");
}

const replyForm = document.getElementById("reply-form");
if (replyForm) {
  replyForm.addEventListener("submit", function (event) {
    event.preventDefault();
    sendTicketForm(replyForm, "/api/admin/support-reply.php", "reply");
  });
}

const statusForm = document.getElementById("status-form");
if (statusForm) {
  statusForm.addEventListener("submit", function (event) {
    event.preventDefault();
    sendTicketForm(statusForm, "/api/admin/support-status.php", "status");
  });
}
