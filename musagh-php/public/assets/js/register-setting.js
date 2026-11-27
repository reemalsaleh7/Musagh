/*
 * Settings -> Cash register: "Require an open register to sell" (/api/register/setting.php).
 * The switch goes back to its saved state when the server refuses; the message says what happened.
 */
(() => {
  const root = document.querySelector("[data-register-setting]");
  if (!root) return;
  const toggle = root.querySelector("input[type=checkbox]");
  const message = root.querySelector("[data-register-setting-message]");
  const say = (tone, ar, en) => { message.dataset.tone = tone; message.textContent = tx(ar, en); };
  toggle.addEventListener("change", async () => {
    const on = toggle.checked;
    toggle.disabled = true;
    say("info", "جارٍ الحفظ…", "Saving…");
    const result = await postJson("/api/register/setting.php", { require_open_register: on });
    toggle.disabled = false;
    if (!result.ok) {
      toggle.checked = !on;
      say("error", "لم يُحفظ: " + errorMessage(result.data && result.data.error), "Not saved: " + errorMessage(result.data && result.data.error));
      return;
    }
    if (on) say("success", "حُفظ. لن يُسمح بالبيع أو الاسترداد في فرع ليس فيه صندوق مفتوح.", "Saved. Sales and refunds are refused in a branch with no open register.");
    else say("success", "حُفظ. يمكن البيع بدون صندوق مفتوح؛ تُسجَّل المبيعات خارج الورديات.", "Saved. Selling is allowed without an open register; those sales are recorded outside any shift.");
  });
})();
