/*
 * Shared behaviour for signed-in pages:
 *   - sidebar: collapse on desktop (remembered in a cookie), slide-in menu on phones/tablets
 *   - manager's active-branch selector
 *   - toast messages, dialogs and form helpers used by the page scripts
 */

/* ---------- Sidebar ---------- */

function toggleSidebar() {
  const collapsed = document.body.classList.toggle("sidebar-collapsed");
  document.cookie = "musagh_sidebar=" + (collapsed ? "collapsed" : "expanded") + "; path=/; max-age=31536000; SameSite=Lax";
}

function openMenu() {
  document.body.classList.add("menu-open");
}

function closeMenu() {
  document.body.classList.remove("menu-open");
}

/* ---------- Active branch (managers) ---------- */

async function chooseBranch(event) {
  const result = await postJson("/api/set-active-branch.php", { branch_id: event.target.value });
  if (result.ok) {
    window.location.reload();
  } else {
    showToast(errorMessage(result.data.error), "error");
  }
}

/* ---------- Toast messages ---------- */

/**
 * Shows a short message for 4 seconds.
 * The same notice is never shown twice: a toast with the same text, or with the same
 * group name (optional third argument, e.g. "review-check"), replaces the one already shown.
 */
function showToast(message, type, group) {
  const area = document.getElementById("toast-area");
  area.querySelectorAll(".toast").forEach(function (oldToast) {
    if (oldToast.textContent === message || (group && oldToast.dataset.group === group)) oldToast.remove();
  });
  const toast = document.createElement("div");
  toast.className = "toast toast-" + (type || "success");
  toast.textContent = message;
  if (group) toast.dataset.group = group;
  area.appendChild(toast);
  setTimeout(function () { toast.remove(); }, 4000);
}

/* ---------- Dialogs (<dialog> elements) ---------- */

function openDialog(dialogId) {
  const dialog = document.getElementById(dialogId);
  clearFieldErrors(dialog);
  dialog.showModal();
}

function closeDialog(element) {
  element.closest("dialog").close();
}

/* ---------- Forms ---------- */

/** Reads every named field of a form into an object (checkboxes become true/false). */
function readForm(form) {
  const values = {};
  form.querySelectorAll("[name]").forEach(function (field) {
    values[field.name] = field.type === "checkbox" ? field.checked : field.value.trim();
  });
  return values;
}

/** Fills a form from an object (used to open the edit dialog with current values). */
function fillForm(form, values) {
  form.querySelectorAll("[name]").forEach(function (field) {
    const value = values[field.name];
    if (field.type === "checkbox") {
      field.checked = value === true;
    } else {
      field.value = value === undefined || value === null ? "" : value;
    }
  });
}

function clearFieldErrors(container) {
  container.querySelectorAll(".field-error").forEach(function (element) { element.textContent = ""; });
  container.querySelectorAll("[aria-invalid]").forEach(function (element) { element.removeAttribute("aria-invalid"); });
}

/** Shows the server's error code for each field under the matching input. */
function showFieldErrors(form, fieldErrors) {
  clearFieldErrors(form);
  for (const fieldName in fieldErrors) {
    const input = form.querySelector("[name='" + fieldName + "']");
    if (!input) continue;
    input.setAttribute("aria-invalid", "true");
    const errorElement = input.closest(".form-field").querySelector(".field-error");
    if (errorElement) errorElement.textContent = t("field." + fieldErrors[fieldName]);
  }
}

/**
 * Sends a form to an API endpoint. On success calls onSuccess(data);
 * on failure shows field errors or a toast.
 */
async function submitForm(form, url, extraValues, onSuccess) {
  const button = form.querySelector("[type='submit']");
  if (button) button.disabled = true;
  const result = await postJson(url, Object.assign(readForm(form), extraValues || {}));
  if (button) button.disabled = false;

  if (result.ok) {
    onSuccess(result.data);
    return;
  }
  if (result.data.fields) {
    showFieldErrors(form, result.data.fields);
  }
  showToast(errorMessage(result.data.error), "error");
}

/** Copies text to the clipboard and confirms with a toast. */
async function copyText(text) {
  try {
    await navigator.clipboard.writeText(text);
    showToast(tx("تم النسخ", "Copied"));
  } catch {
    window.prompt(tx("انسخ الرابط:", "Copy the link:"), text);
  }
}

/* ---------- Invitations (activation links) ---------- */

/**
 * Shows the "Invitation sent" dialog. In local development the server also returns the
 * activation link (emails are only saved to storage/outbox), so it is shown with a copy button.
 * The page reloads when the dialog is closed, to show the updated lists.
 */
function showActivationResult(developmentLink) {
  const dialog = document.getElementById("activation-result-dialog");
  const linkBox = document.getElementById("development-link-box");
  linkBox.hidden = !developmentLink;
  document.getElementById("development-link-text").textContent = developmentLink || "";
  document.getElementById("copy-development-link").onclick = function () { copyText(developmentLink); };
  document.getElementById("activation-result-done").onclick = function () { window.location.reload(); };
  dialog.addEventListener("close", function () { window.location.reload(); });
  dialog.showModal();
}

/** Buttons with data-action="resend-activation" data-account-id="12". */
async function resendActivation(button) {
  button.disabled = true;
  const result = await postJson("/api/resend-activation.php", { account_id: button.dataset.accountId });
  button.disabled = false;
  if (result.ok) {
    showActivationResult(result.data.development_activation_link);
  } else {
    showToast(errorMessage(result.data.error), "error");
  }
}

/* ---------- Wire up the layout ---------- */

document.addEventListener("DOMContentLoaded", function () {
  document.querySelectorAll("[data-action='toggle-sidebar']").forEach(function (b) { b.addEventListener("click", toggleSidebar); });
  document.querySelectorAll("[data-action='open-menu']").forEach(function (b) { b.addEventListener("click", openMenu); });
  document.querySelectorAll("[data-action='close-menu']").forEach(function (b) { b.addEventListener("click", closeMenu); });
  document.querySelectorAll("[data-action='choose-branch']").forEach(function (s) { s.addEventListener("change", chooseBranch); });
  document.querySelectorAll("[data-action='close-dialog']").forEach(function (b) {
    b.addEventListener("click", function () { closeDialog(b); });
  });
  document.querySelectorAll("[data-action='copy']").forEach(function (b) {
    b.addEventListener("click", function () { copyText(b.dataset.copy); });
  });
  document.querySelectorAll("[data-action='resend-activation']").forEach(function (b) {
    b.addEventListener("click", function () { resendActivation(b); });
  });

  // Close the account menu when clicking elsewhere or pressing Escape
  document.addEventListener("click", function (event) {
    document.querySelectorAll("details.account-menu[open]").forEach(function (menu) {
      if (!menu.contains(event.target)) menu.removeAttribute("open");
    });
  });
  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape") {
      closeMenu();
      document.querySelectorAll("details.account-menu[open]").forEach(function (menu) { menu.removeAttribute("open"); });
    }
  });
});
