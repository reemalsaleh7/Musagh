/*
 * Shop manager support (support.php): new request and reply, sent to /api/support/manager.php.
 * Success is shown only after the server confirms; errors stay visible (red) until the next attempt.
 */
(() => {
  function say(element, tone, text) {
    element.dataset.tone = tone;
    element.textContent = text;
  }
  async function send(form, body, statusElement, onDone) {
    if (form.dataset.busy === "1") return;
    clearFieldErrors(form);
    say(statusElement, "", "");
    form.dataset.busy = "1";
    const button = form.querySelector("[type=submit]");
    button.disabled = true;
    const result = await postJson("/api/support/manager.php", body);
    form.dataset.busy = "0";
    button.disabled = false;
    if (!result.ok) {
      if (result.data.fields) showFieldErrors(form, result.data.fields);
      say(statusElement, "error", errorMessage(result.data.error));
      const first = form.querySelector("[aria-invalid=true]");
      if (first) first.focus();
      return;
    }
    onDone(result.data);
  }

  const create = document.getElementById("manager-new-request");
  if (create) {
    create.addEventListener("submit", event => {
      event.preventDefault();
      const missing = {};
      if (create.elements.subject.value.trim() === "") missing.subject = "required";
      if (create.elements.description.value.trim() === "") missing.description = "required";
      if (Object.keys(missing).length) { showFieldErrors(create, missing); create.querySelector("[aria-invalid=true]").focus(); return; }
      send(create, { action: "create", subject: create.elements.subject.value, description: create.elements.description.value, branch_id: create.elements.branch_id.value },
        document.getElementById("ns-status"),
        data => { window.location.href = "/support.php?id=" + data.ticket_id + "&created=1"; });
    });
  }

  const reply = document.getElementById("manager-reply");
  if (reply) {
    reply.addEventListener("submit", event => {
      event.preventDefault();
      if (reply.elements.message.value.trim() === "") { showFieldErrors(reply, { message: "required" }); reply.elements.message.focus(); return; }
      send(reply, { action: "reply", ticket_id: reply.dataset.ticketId, message: reply.elements.message.value }, document.getElementById("mr-status"),
        () => { window.location.reload(); });
    });
  }
})();
