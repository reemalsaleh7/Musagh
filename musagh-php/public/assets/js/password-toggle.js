/*
 * Show / hide password buttons (src/views/password_field.php).
 *
 * - Passwords are hidden by default; one click shows the password, another click hides it.
 * - The button label follows the state and the language: "Show password" / "Hide password"
 *   (إظهار / إخفاء كلمة المرور), plus aria-pressed for screen readers.
 * - When the form is sent, every password in it is hidden again, so it is never left visible
 *   on screen or offered for saving as plain text.
 */

const PASSWORD_TOGGLE_LABELS = {
  show: { ar: "إظهار كلمة المرور", en: "Show password" },
  hide: { ar: "إخفاء كلمة المرور", en: "Hide password" },
};

function setPasswordVisible(button, visible) {
  const input = document.getElementById(button.dataset.passwordToggle);
  if (!input) return;
  input.type = visible ? "text" : "password";
  button.setAttribute("aria-pressed", visible ? "true" : "false");
  button.classList.toggle("is-visible", visible);

  const label = visible ? PASSWORD_TOGGLE_LABELS.hide : PASSWORD_TOGGLE_LABELS.show;
  button.dataset.arTitle = label.ar;
  button.dataset.enTitle = label.en;
  const text = getLanguage() === "ar" ? label.ar : label.en;
  button.title = text;
  button.setAttribute("aria-label", text);
}

document.querySelectorAll("[data-password-toggle]").forEach(function (button) {
  setPasswordVisible(button, false);   // Hidden by default, with the label in the page language
  button.hidden = false;               // The button is only useful when this script runs

  button.addEventListener("click", function () {
    setPasswordVisible(button, button.getAttribute("aria-pressed") !== "true");
  });

  const form = button.closest("form");
  if (form && !form.dataset.passwordToggleReady) {
    form.dataset.passwordToggleReady = "1";
    form.addEventListener("submit", function () {
      form.querySelectorAll("[data-password-toggle]").forEach(function (other) {
        setPasswordVisible(other, false);
      });
    });
  }
});
