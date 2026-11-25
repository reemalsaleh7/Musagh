/*
 * Platform administrator: "Edit subscription" (admin-subscription.php, src/subscription_edit.php).
 * Step 1: the current values and the new plan / start / end + a required reason (end after start, something must change).
 * Step 2: a summary (now -> after the change), the reason, and a warning when the new plan does not fit the shop's active
 *         branches or accounts (nothing is switched off). Save sends the values the form was made from, so a change made in
 *         the meantime is never overwritten; the server checks everything again.
 */
(() => {
  const dialog = document.getElementById("edit-sub-dialog");
  const opener = document.querySelector("[data-action='open-edit-sub']");
  if (!dialog || !opener) return;
  const form = dialog.querySelector("form");
  const plan = form.elements.plan_version_id, start = form.elements.start_date, end = form.elements.end_date, reason = form.elements.reason;
  const error = dialog.querySelector("[data-edit-error]");
  const steps = [...dialog.querySelectorAll("[data-edit-step]")];
  const back = dialog.querySelector("[data-edit-back]"), review = dialog.querySelector("[data-edit-review]"), save = dialog.querySelector("[data-edit-save]");
  const capacityBox = dialog.querySelector("[data-edit-capacity]");
  const d = dialog.dataset;
  const currentOption = plan.querySelector("option[value='" + d.expectedVersion + "']");
  const currentName = dialog.querySelector("[data-current-plan]").textContent.trim();
  let capacity = [];

  function step(n) {
    steps.forEach(s => { s.hidden = s.dataset.editStep !== String(n); });
    back.hidden = n === 1; review.hidden = n !== 1; save.hidden = n !== 2;
    error.textContent = "";
  }
  opener.addEventListener("click", () => { step(1); dialog.showModal(); plan.focus(); });
  back.addEventListener("click", () => step(1));

  function row(label, now, after) {
    const tr = document.createElement("tr");
    if (now !== after) tr.className = "is-changed";
    const th = document.createElement("th"); th.scope = "row"; th.textContent = label;
    const a = document.createElement("td"); a.textContent = now;
    const b = document.createElement("td"); b.textContent = after + (now === after ? " " + tx("(دون تغيير)", "(no change)") : "");
    [a, b].forEach(td => { if (/^\d{4}-/.test(td.textContent)) td.dir = "ltr"; });
    tr.append(th, a, b);
    return tr;
  }

  review.addEventListener("click", () => {
    const option = plan.selectedOptions[0];
    if (!start.value || !end.value) { error.textContent = tx("اختر تاريخ البداية وتاريخ النهاية.", "Choose the start and end dates."); return; }
    if (end.value <= start.value) { error.textContent = tx("تاريخ النهاية يجب أن يكون بعد تاريخ البداية.", "The end date must be after the start date."); end.focus(); return; }
    if (option.value === d.expectedVersion && start.value === d.expectedStart && end.value === d.expectedEnd) {
      error.textContent = tx("لم يتغير شيء بعد.", "Nothing has changed yet."); return;
    }
    if (reason.value.trim().length < 5) { error.textContent = tx("اكتب سبب التعديل (5 أحرف على الأقل).", "Write the reason for the change (at least 5 characters)."); reason.focus(); return; }
    const body = dialog.querySelector("[data-edit-summary]");
    body.replaceChildren(
      row(tx("الباقة", "Plan"), currentOption ? currentOption.dataset.name : currentName, option.dataset.name),
      row(tx("البداية", "Start"), d.expectedStart, start.value),
      row(tx("النهاية", "End"), d.expectedEnd, end.value));
    dialog.querySelector("[data-edit-reason]").textContent = reason.value.trim();
    // The new plan against what the shop uses now (a warning only)
    capacity = [];
    const maxBranches = option.dataset.maxBranches, maxUsers = option.dataset.maxUsers;
    if (maxBranches !== "" && Number(d.usageBranches) > Number(maxBranches)) capacity.push(tx("الفروع النشطة " + d.usageBranches + " والباقة تسمح بـ " + maxBranches, "Active branches " + d.usageBranches + ", the plan allows " + maxBranches));
    if (maxUsers !== "" && Number(d.usageUsers) > Number(maxUsers)) capacity.push(tx("الحسابات " + d.usageUsers + " والباقة تسمح بـ " + maxUsers, "Accounts " + d.usageUsers + ", the plan allows " + maxUsers));
    capacityBox.hidden = capacity.length === 0;
    capacityBox.textContent = capacity.length ? tx("تنبيه: الباقة الجديدة لا تستوعب ما يستخدمه المحل الآن — ", "Warning: the new plan does not fit what the shop uses now — ")
      + capacity.join("، ") + tx(". لن يُعطَّل شيء تلقائيًا؛ بالحفظ تؤكد أنك اطلعت على ذلك.", ". Nothing will be switched off; saving confirms you have seen this.") : "";
    step(2);
    save.focus();
  });

  const messages = {
    STALE_SUBSCRIPTION: ["تغيّر هذا الاشتراك منذ فتح الصفحة. أعد تحميل الصفحة ثم عدّل من جديد.", "This subscription changed since the page was opened. Reload the page and edit again."],
    PERIOD_OVERLAP: ["التواريخ تتداخل مع فترة أخرى لهذا المحل", "The dates overlap another period of this shop"],
    NO_CHANGE: ["لم يتغير شيء.", "Nothing changed."],
    SUBSCRIPTION_CANCELLED: ["هذا الاشتراك مُلغى ولا يمكن تعديله.", "This subscription is cancelled and cannot be edited."],
    CAPACITY_CONFIRMATION: ["الباقة لا تستوعب الاستخدام الحالي؛ راجع التنبيه ثم احفظ.", "The plan does not fit the current usage; check the warning, then save."],
  };
  form.addEventListener("submit", async event => {
    event.preventDefault();
    save.disabled = true; back.disabled = true;
    const result = await postJson("/api/admin/subscription-billing.php", {
      operation: "period_edit", shop_id: Number(d.shopId), subscription_id: Number(d.subscriptionId), plan_version_id: Number(plan.value),
      start_date: start.value, end_date: end.value, reason: reason.value.trim(), confirm_capacity: capacity.length > 0,
      expected: { plan_version_id: Number(d.expectedVersion), start_date: d.expectedStart, end_date: d.expectedEnd },
    });
    save.disabled = false; back.disabled = false;
    if (!result.ok) {
      const code = result.data && result.data.error;
      const fields = (result.data && result.data.fields) || {};
      const text = messages[code] ? tx(...messages[code]) : errorMessage(code);
      error.textContent = code === "PERIOD_OVERLAP" ? text + " (" + fields.start_date + " → " + fields.end_date + ")." : text;
      return;
    }
    showToast(tx("حُفظ تعديل الاشتراك وسُجّل في السجل. الفواتير والمدفوعات لم تتغير.", "The subscription change was saved and logged. Invoices and payments did not change."), "success");
    setTimeout(() => window.location.reload(), 900);
  });
})();
