/*
 * Login page behaviour.
 * Checks the fields in the browser for quick feedback, then asks the server
 * (/api/login.php) to verify the password. The server makes the real decision.
 */

const loginForm = document.getElementById("login-form");
const emailInput = document.getElementById("email");
const passwordInput = document.getElementById("password");
const loginButton = document.getElementById("login-button");
let lastServerError = "";

function isValidEmail(email) {
  return /^\S+@\S+\.\S+$/.test(email);
}

function showFieldError(input, errorElementId, message) {
  document.getElementById(errorElementId).textContent = message;
  input.setAttribute("aria-invalid", message ? "true" : "false");
}

function showFormMessage(message) {
  const box = document.getElementById("form-message");
  document.getElementById("form-message-text").textContent = message;
  box.hidden = !message;
}

function validateLoginForm() {
  const emailMessage = isValidEmail(emailInput.value.trim())
    ? ""
    : tx("أدخل بريدًا إلكترونيًا صحيحًا", "Enter a valid email address");
  const passwordMessage = passwordInput.value.length >= 8
    ? ""
    : tx("كلمة المرور 8 أحرف على الأقل", "Password must be at least 8 characters");

  showFieldError(emailInput, "email-error", emailMessage);
  showFieldError(passwordInput, "password-error", passwordMessage);

  return emailMessage === "" && passwordMessage === "";
}

async function submitLogin(event) {
  event.preventDefault();
  lastServerError = "";
  showFormMessage("");

  if (!validateLoginForm()) {
    return;
  }

  loginButton.disabled = true;
  const result = await postJson("/api/login.php", {
    email: emailInput.value.trim(),
    password: passwordInput.value,
  });
  loginButton.disabled = false;

  if (result.ok) {
    window.location.href = result.data.account.home_path;
    return;
  }

  lastServerError = result.data.error || "generic";
  showFormMessage(errorMessage(lastServerError));
  passwordInput.value = "";
  passwordInput.focus();
}

loginForm.addEventListener("submit", submitLogin);

// Re-translate any visible messages when the language changes.
document.addEventListener("languagechange", function () {
  if (document.getElementById("email-error").textContent || document.getElementById("password-error").textContent) {
    validateLoginForm();
  }
  if (lastServerError) {
    showFormMessage(errorMessage(lastServerError));
  }
});
