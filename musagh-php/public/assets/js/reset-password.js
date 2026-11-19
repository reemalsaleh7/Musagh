/*
 * Reset password page: checks both passwords match, then sends the new password to the server.
 */

const resetForm = document.getElementById("reset-form");
let lastResetError = "";

function showResetError(code) {
  lastResetError = code;
  document.getElementById("reset-error").textContent = code ? errorMessage(code) : "";
}

async function submitPasswordReset(event) {
  event.preventDefault();

  const password = document.getElementById("password").value;
  const confirmation = document.getElementById("password-confirm").value;

  if (password.length < 8) {
    showResetError("PASSWORD_TOO_SHORT");
    return;
  }
  if (password !== confirmation) {
    showResetError("PASSWORDS_DONT_MATCH");
    return;
  }
  showResetError("");

  const button = document.getElementById("reset-button");
  button.disabled = true;
  const result = await postJson("/api/reset-password.php", {
    token: resetForm.dataset.token,
    password: password,
  });
  button.disabled = false;

  if (result.ok) {
    resetForm.hidden = true;
    document.getElementById("reset-success").hidden = false;
    return;
  }
  showResetError(result.data.error || "generic");
}

if (resetForm) {
  resetForm.addEventListener("submit", submitPasswordReset);
  document.addEventListener("languagechange", function () {
    if (lastResetError) showResetError(lastResetError);
  });
}
