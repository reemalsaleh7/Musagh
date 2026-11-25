/*
 * Approvals page: sends the manager's decision to /api/approvals/*.php (with the CSRF token).
 *
 * Each form has: data-endpoint, data-id-field / data-id (which request), data-reason-rule
 * ("reject" = a reason is needed to reject, "always" = always needed) and optionally
 * data-reason-name (the field name the server expects, "reason" by default).
 * The browser checks the reason for quick feedback; the server checks everything again.
 * Buttons are disabled while the request is sent, so a double click sends only one decision.
 */

function approvalMessage(form, text) {
  form.querySelector(".approval-error").textContent = text;
}

async function submitApproval(event) {
  event.preventDefault();
  const form = event.currentTarget;
  const decision = event.submitter ? event.submitter.value : "approve";
  const reasonField = form.querySelector(".approval-reason");
  const reason = reasonField.value.trim();
  const rule = form.dataset.reasonRule;
  // "Reject" first opens the reason field (needed to reject); the next "Reject" sends it
  const reasonWrap = form.querySelector(".approval-reason-wrap");
  if (decision === "reject" && reasonWrap && reasonWrap.hidden) {
    reasonWrap.hidden = false;
    reasonField.focus();
    approvalMessage(form, "");
    return;
  }

  if (reason === "" && (rule === "always" || decision === "reject")) {
    approvalMessage(form, errorMessage("REASON_REQUIRED"));
    reasonField.setAttribute("aria-invalid", "true");
    reasonField.focus();
    return;
  }
  reasonField.removeAttribute("aria-invalid");
  approvalMessage(form, "");

  const body = {};
  body[form.dataset.idField] = Number(form.dataset.id);
  body[form.dataset.reasonName || "reason"] = reason;
  if (decision === "approve" || decision === "reject") body.decision = decision;
  const outcome = form.querySelector("input[name='outcome']:checked");
  if (outcome) body.outcome = outcome.value;

  const buttons = form.querySelectorAll("button");
  buttons.forEach(function (button) {
    button.dataset.wasDisabled = button.disabled ? "1" : "";   // e.g. "Approve" when the request can only be rejected
    button.disabled = true;
  });
  const result = await postJson(form.dataset.endpoint, body);

  if (result.ok) {
    showToast(tx("تم حفظ القرار", "Decision saved"));
    window.location.reload();
    return;
  }
  buttons.forEach(function (button) { button.disabled = button.dataset.wasDisabled === "1"; });
  approvalMessage(form, errorMessage(result.data.error || "generic"));
  if (result.status === 409 || result.status === 404) {
    // Already decided or no longer possible: show the current state
    setTimeout(function () { window.location.reload(); }, 2500);
  }
}

document.querySelectorAll(".approval-form").forEach(function (form) {
  form.addEventListener("submit", submitApproval);
});

/*
 * Opened from a notification (#request-<type>-<id>): bring that card into view below the top bar, mark it with a calm,
 * temporary highlight and the label "The update you opened", and move focus to it.
 */
(function () {
  const id = decodeURIComponent(window.location.hash.slice(1));
  if (!id.startsWith("request-")) return;
  const card = document.getElementById(id);
  if (!card) return;
  const tag = document.createElement("span");
  tag.className = "req-target-tag";
  tag.textContent = tx("التحديث المقصود", "The update you opened");
  const head = card.querySelector(".req-head");
  if (head) head.after(tag); else card.prepend(tag);
  card.classList.add("is-target");
  const reduce = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  requestAnimationFrame(function () {
    card.scrollIntoView({ block: "start", behavior: reduce ? "auto" : "smooth" });
    card.focus({ preventScroll: true });
  });
  setTimeout(function () { card.classList.add("is-fading"); }, 6000);
  setTimeout(function () { card.classList.remove("is-target", "is-fading"); tag.remove(); }, 7500);
})();
