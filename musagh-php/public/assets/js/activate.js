/*
 * Activation page: checks both passwords match, then sends the new password to the server.
 */

const activateForm = document.getElementById("activate-form");
let lastActivateError = "";

function showActivateError(code) {
  lastActivateError = code;
  document.getElementById("activate-error").textContent = code ? errorMessage(code) : "";
}

async function submitActivation(event) {
  event.preventDefault();

  const password = document.getElementById("password").value;
  const confirmation = document.getElementById("password-confirm").value;

  if (password.length < 8) {
    showActivateError("PASSWORD_TOO_SHORT");
    return;
  }
  if (password !== confirmation) {
    showActivateError("PASSWORDS_DONT_MATCH");
    return;
  }
  showActivateError("");

  const button = document.getElementById("activate-button");
  button.disabled = true;
  const result = await postJson("/api/activate.php", {
    token: activateForm.dataset.token,
    password: password,
  });
  button.disabled = false;

  if (result.ok) {
    activateForm.hidden = true;
    document.getElementById("activate-success").hidden = false;
    return;
  }
  showActivateError(result.data.error || "generic");
}

if (activateForm) {
  activateForm.addEventListener("submit", submitActivation);
  document.addEventListener("languagechange", function () {
    if (lastActivateError) showActivateError(lastActivateError);
  });
}
