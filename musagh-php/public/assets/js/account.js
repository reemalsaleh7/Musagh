/*
 * Shop manager: edit own name, phone and email (account.php -> /api/account/update-profile.php).
 * The server decides everything (own account only, CSRF, current password for a new email, unique email); the page
 * shows success only after the server confirms, and keeps an error visible until the next attempt.
 */
(() => {
  const form = document.getElementById("profile-form");
  if (!form) return;
  const view = document.querySelector("[data-profile-view]");
  const editButton = document.querySelector("[data-action=edit-profile]");
  const confirmBox = form.querySelector("[data-email-confirm]");
  const message = document.getElementById("profile-message");
  const email = form.elements.email;

  function say(tone, ar, en) {
    message.dataset.tone = tone || "";
    message.textContent = ar || en ? tx(ar, en) : "";
  }
  function emailChanged() {
    return email.value.trim().toLowerCase() !== form.dataset.email;
  }
  function syncConfirm() {
    confirmBox.hidden = !emailChanged();
    if (confirmBox.hidden) form.elements.current_password.value = "";
  }
  function open(show) {
    form.hidden = !show;
    view.hidden = show;
    editButton.hidden = show;
    editButton.setAttribute("aria-expanded", show ? "true" : "false");
    if (show) {
      say("", "", "");
      form.elements.name_ar.focus();
    } else {
      form.reset();
      clearFieldErrors(form);
      syncConfirm();
      editButton.focus();
    }
  }
  function show(element, text, ltr) {
    element.replaceChildren();
    if (!text) {
      const dash = document.createElement("span");
      dash.className = "muted-text";
      dash.textContent = "—";
      element.append(dash);
    } else if (ltr) {
      const bdi = document.createElement("bdi");
      bdi.dir = "ltr";
      bdi.textContent = text;
      element.append(bdi);
    } else {
      element.textContent = text;
    }
  }

  editButton.addEventListener("click", () => open(true));
  form.querySelector("[data-action=cancel-profile]").addEventListener("click", () => open(false));
  email.addEventListener("input", syncConfirm);
  form.addEventListener("keydown", event => { if (event.key === "Escape") open(false); });

  form.addEventListener("submit", async event => {
    event.preventDefault();
    if (form.dataset.busy === "1") return;
    clearFieldErrors(form);
    if (emailChanged() && form.elements.current_password.value === "") {
      showFieldErrors(form, { current_password: "required" });
      form.elements.current_password.focus();
      return;
    }
    form.dataset.busy = "1";
    const buttons = form.querySelectorAll("button");
    buttons.forEach(b => { b.disabled = true; });
    const values = {
      name_ar: form.elements.name_ar.value, name_en: form.elements.name_en.value, phone: form.elements.phone.value,
      email: email.value, current_password: emailChanged() ? form.elements.current_password.value : "",
    };
    const result = await postJson("/api/account/update-profile.php", values);
    form.dataset.busy = "0";
    buttons.forEach(b => { b.disabled = false; });

    if (!result.ok) {
      if (result.data.fields) showFieldErrors(form, result.data.fields);
      const first = form.querySelector("[aria-invalid=true]");
      if (first) first.focus();
      say("error", errorMessage(result.data.error), errorMessage(result.data.error));
      return;
    }
    const saved = result.data.account;
    view.querySelectorAll("[data-value]").forEach(dd => {
      const key = dd.dataset.value;
      show(dd, saved[key], key !== "name_ar");
    });
    ["name_ar", "name_en", "phone", "email"].forEach(key => { form.elements[key].defaultValue = saved[key] || ""; });
    form.dataset.email = saved.email.toLowerCase();
    // The header name and the profile heading follow the saved name
    document.querySelectorAll("[data-account-name], .account-name, .account-menu-header strong").forEach(el => {
      el.dataset.ar = saved.name_ar; el.dataset.en = saved.name_en; el.textContent = tx(saved.name_ar, saved.name_en);
    });
    const menuEmail = document.querySelector(".account-menu-header .ltr");
    if (menuEmail) menuEmail.textContent = saved.email;
    open(false);
    const changed = result.data.changed || [];
    if (changed.length === 0) say("info", "لم يتغير شيء.", "Nothing changed.");
    else if (changed.includes("email")) {
      say("success", "حُفظت البيانات. بريد تسجيل الدخول الآن: " + saved.email + (result.data.old_email_notified ? " — أُرسل إشعار إلى بريدك السابق." : ""),
        "Details saved. Your sign-in email is now " + saved.email + (result.data.old_email_notified ? " — a notice was sent to your previous email." : ""));
    } else say("success", "حُفظت البيانات.", "Details saved.");
    message.focus({ preventScroll: false });
  });
})();
