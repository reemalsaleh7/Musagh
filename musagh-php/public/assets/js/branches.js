/*
 * Branches & Access page (shop manager):
 *   - new / edit branch dialog
 *   - each branch card's shared account form (email + permission switches + enable/disable)
 */

const branchForm = document.getElementById("branch-form");
const PERMISSION_NAMES = ["inventory", "transfers", "sales", "invoice_print", "support"];

/* ---------- Branch dialog ---------- */

function setBranchDialogTitle(isNew) {
  const title = document.getElementById("branch-dialog-title");
  title.dataset.ar = isNew ? "فرع جديد" : "تعديل الفرع";
  title.dataset.en = isNew ? "New branch" : "Edit branch";
  title.textContent = tx(title.dataset.ar, title.dataset.en);
}

function openNewBranchDialog() {
  fillForm(branchForm, { discount_limit_percent: "5", is_active: true });
  setBranchDialogTitle(true);
  openDialog("branch-dialog");
}

function openEditBranchDialog(button) {
  fillForm(branchForm, JSON.parse(button.dataset.branch));
  setBranchDialogTitle(false);
  openDialog("branch-dialog");
}

branchForm.addEventListener("submit", function (event) {
  event.preventDefault();
  submitForm(branchForm, "/api/branches/save-branch.php", {}, function () {
    window.location.reload();
  });
});

/* ---------- Branch account forms ---------- */

/** Reads one card's account form: email, the five permissions and an optional status change. */
function readAccountForm(form, status) {
  const permissions = {};
  PERMISSION_NAMES.forEach(function (name) {
    permissions[name] = form.elements["perm_" + name].checked;
  });
  return {
    branch_id: form.dataset.branchId,
    email: form.elements.email.value.trim(),
    permissions: permissions,
    status: status || null,
  };
}

async function saveBranchAccount(form, status) {
  clearFieldErrors(form);
  const result = await postJson("/api/branches/save-branch-account.php", readAccountForm(form, status));

  if (!result.ok) {
    if (result.data.fields) showFieldErrors(form, result.data.fields);
    showToast(errorMessage(result.data.error), "error");
    return;
  }
  if (result.data.invitation_sent) {
    showActivationResult(result.data.development_activation_link);   // Link is null with a real mail server
    return;
  }
  window.location.reload();
}

document.querySelectorAll(".branch-account-form").forEach(function (form) {
  // Unsaved changes: a note next to Save; the permission summary follows the switches
  const note = form.querySelector("[data-unsaved]");
  const count = form.querySelector("[data-perm-count]");
  form.addEventListener("input", function () {
    if (note) note.hidden = false;
    if (count) {
      const on = form.querySelectorAll(".switch:checked").length, total = count.dataset.total;
      count.dataset.ar = on + " من " + total + " مفعّلة";
      count.dataset.en = on + " of " + total + " on";
      count.textContent = tx(count.dataset.ar, count.dataset.en);
    }
  });
  form.addEventListener("submit", function (event) {
    event.preventDefault();
    saveBranchAccount(form, null);
  });
  form.querySelectorAll("[data-action='set-account-status']").forEach(function (button) {
    button.addEventListener("click", function () {
      saveBranchAccount(form, button.dataset.status);
    });
  });
});

document.querySelectorAll("[data-action='new-branch']").forEach(function (button) {
  button.addEventListener("click", openNewBranchDialog);
});
document.querySelectorAll("[data-action='edit-branch']").forEach(function (button) {
  button.addEventListener("click", function () { openEditBranchDialog(button); });
});

/* ---------- Reset an active branch account's password ---------- */

const resetPasswordForm = document.getElementById("reset-password-form");

function showResetError(code) {
  const element = resetPasswordForm.querySelector("[data-reset-error]");
  element.textContent = code ? errorMessage(code) : "";
}

function openResetPasswordDialog(button) {
  resetPasswordForm.reset();
  showResetError("");
  resetPasswordForm.elements.branch_id.value = button.dataset.branchId;
  const name = resetPasswordForm.querySelector("[data-reset-branch-name]");
  name.dataset.ar = "الفرع: " + button.dataset.branchNameAr;
  name.dataset.en = "Branch: " + button.dataset.branchNameEn;
  name.textContent = tx(name.dataset.ar, name.dataset.en);
  openDialog("reset-password-dialog");
}

if (resetPasswordForm) {
  resetPasswordForm.addEventListener("submit", async function (event) {
    event.preventDefault();
    const password = resetPasswordForm.elements.password.value;
    const confirmation = resetPasswordForm.elements.password_confirmation.value;
    // Same policy as the server (check_new_password); the server checks again.
    if (password.length < 8) return showResetError("PASSWORD_TOO_SHORT");
    if (new TextEncoder().encode(password).length > 72) return showResetError("PASSWORD_TOO_LONG");
    if (password !== confirmation) return showResetError("PASSWORDS_DONT_MATCH");
    showResetError("");
    if (!window.confirm(tx("تعيين كلمة مرور جديدة لهذا الفرع؟ سيتم تسجيل خروج جميع الأجهزة المسجّلة بالحساب.",
                           "Set a new password for this branch? Every device signed in to the account will be signed out."))) return;

    const button = resetPasswordForm.querySelector("[type='submit']");
    button.disabled = true;
    const result = await postJson("/api/branches/reset-branch-password.php", {
      branch_id: Number(resetPasswordForm.elements.branch_id.value),
      password: password,
      password_confirmation: confirmation,
    });
    button.disabled = false;

    if (!result.ok) {
      showResetError(result.data.error || "generic");
      showToast(errorMessage(result.data.error), "error");
      return;
    }
    resetPasswordForm.reset();   // Never leave the password in the form
    closeDialog(resetPasswordForm);
    showToast(tx("تمت إعادة تعيين كلمة المرور. شارك كلمة المرور الجديدة مع موظفي الفرع بأمان.",
                 "Password reset. Share the new password with the branch staff securely."), "success");
  });
}

document.querySelectorAll("[data-action='reset-branch-password']").forEach(function (button) {
  button.addEventListener("click", function () { openResetPasswordDialog(button); });
});
