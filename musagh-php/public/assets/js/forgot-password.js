/*
 * Forgot password page: sends the email to the server, then always shows the same message
 * (the server never says whether an account exists).
 */

const forgotForm = document.getElementById("forgot-form");
let lastForgotError = "";

function showForgotError(code) {
  lastForgotError = code;
  document.getElementById("forgot-error").textContent = code ? errorMessage(code) : "";
}

async function submitForgotPassword(event) {
  event.preventDefault();

  const email = document.getElementById("forgot-email").value.trim();
  if (!/^\S+@\S+\.\S+$/.test(email)) {
    showForgotError("VALIDATION");
    return;
  }
  showForgotError("");

  const button = document.getElementById("forgot-button");
  button.disabled = true;
  const result = await postJson("/api/forgot-password.php", { email: email });
  button.disabled = false;

  if (result.ok) {
    forgotForm.hidden = true;
    document.getElementById("forgot-success").hidden = false;
    return;
  }
  showForgotError(result.data.error || "generic");
}

if (forgotForm) {
  forgotForm.addEventListener("submit", submitForgotPassword);
  document.addEventListener("languagechange", function () {
    if (lastForgotError) showForgotError(lastForgotError);
  });
}
