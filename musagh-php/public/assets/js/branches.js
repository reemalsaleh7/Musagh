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
