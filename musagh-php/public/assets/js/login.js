/*
 * Login page behaviour.
 * Stage 1: checks the fields in the browser only.
 * Stage 2 will send them to /api/login.php, which verifies the password on the server.
 */

const loginForm = document.getElementById("login-form");
const emailInput = document.getElementById("email");
const passwordInput = document.getElementById("password");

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
  const emailMessage = isValidEmail(emailInput.value)
    ? ""
    : tx("أدخل بريدًا إلكترونيًا صحيحًا", "Enter a valid email address");
  const passwordMessage = passwordInput.value.length >= 8
    ? ""
    : tx("كلمة المرور 8 أحرف على الأقل", "Password must be at least 8 characters");

  showFieldError(emailInput, "email-error", emailMessage);
  showFieldError(passwordInput, "password-error", passwordMessage);

  return emailMessage === "" && passwordMessage === "";
}

loginForm.addEventListener("submit", function (event) {
  event.preventDefault();
  showFormMessage("");

  if (!validateLoginForm()) {
    return;
  }

  showFormMessage(tx(
    "تسجيل الدخول عبر الخادم سيُفعَّل في المرحلة الثانية من الترحيل.",
    "Server sign-in will be enabled in stage 2 of the migration."
  ));
});

// Re-translate any visible messages when the language changes.
document.addEventListener("languagechange", function () {
  if (document.getElementById("email-error").textContent || document.getElementById("password-error").textContent) {
    validateLoginForm();
  }
  if (!document.getElementById("form-message").hidden) {
    loginForm.requestSubmit();
  }
});
