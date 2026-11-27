/*
 * Manager review of a register closing (public/register-review.php): approve, or return for correction.
 * The note is required to return, and to approve a closing with a difference; the server checks the same rules.
 * Sends POST /api/register/review.php, then reloads the statement with the decision recorded.
 */
(function () {
  "use strict";
  const form = document.getElementById("reg-review-form");
  if (!form) return;
  const note = form.elements.note;
  const errorBox = form.querySelector("[data-review-error]");
  const hasDifference = Number(form.dataset.difference) !== 0;

  function decision() {
    return form.querySelector("input[name=decision]:checked").value;
  }
  function noteRequired() {
    return decision() === "return" || hasDifference;
  }
  function refresh() {
    const d = decision();
    form.querySelector("[data-label='approve-optional']").hidden = !(d === "approve" && !hasDifference);
    form.querySelector("[data-label='approve-required']").hidden = !(d === "approve" && hasDifference);
    form.querySelector("[data-label='return']").hidden = d !== "return";
    form.querySelector("[data-submit='approve']").hidden = d !== "approve";
    form.querySelector("[data-submit='return']").hidden = d !== "return";
    const submit = form.querySelector("[data-review-submit]");
    submit.classList.toggle("button-danger", d === "return");
    submit.classList.toggle("button-primary", d !== "return");
    note.required = noteRequired();
    note.removeAttribute("aria-invalid");
    errorBox.hidden = true;
  }
  form.querySelectorAll("input[name=decision]").forEach(r => r.addEventListener("change", refresh));
  document.addEventListener("languagechange", refresh);
  refresh();

  let busy = false;
  form.addEventListener("submit", async event => {
    event.preventDefault();
    if (busy) return;
    errorBox.hidden = true;
    if (noteRequired() && note.value.trim() === "") {
      note.setAttribute("aria-invalid", "true");
      note.focus();
      errorBox.textContent = errorMessage(decision() === "return" ? "REGISTER_RETURN_REASON_REQUIRED" : "REGISTER_JUSTIFICATION_REQUIRED");
      errorBox.hidden = false;
      return;
    }
    note.removeAttribute("aria-invalid");
    busy = true;
    const button = form.querySelector("[data-review-submit]");
    button.disabled = true;
    const result = await postJson("/api/register/review.php", { closing_id: Number(form.dataset.closing), decision: decision(), note: note.value.trim() });
    if (result.ok) {
      window.location.reload();
      return;
    }
    busy = false;
    button.disabled = false;
    errorBox.textContent = errorMessage(result.data.error);
    errorBox.hidden = false;
  });
})();
