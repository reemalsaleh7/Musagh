/*
 * Cash register page (public/register.php). Actions go to /api/employee.php:
 *   register_open, register_movement (cash in / out), register_close (with the summary key shown on the page).
 * Each action keeps its idempotency key until it succeeds, so sending it again after a network error never
 * records it twice. While a session is open the figures refresh every 30 seconds (register_status).
 */
(function () {
  "use strict";

  const API = "/api/employee.php";

  /* ---------- Money: fils <-> "123.456" ---------- */
  function parseBhd(text) {
    const value = String(text || "").trim();
    if (!/^\d{1,9}(\.\d{0,3})?$/.test(value)) return null;
    const [whole, fraction = ""] = value.split(".");
    return Number(whole) * 1000 + Number((fraction + "000").slice(0, 3));
  }
  function formatFils(fils) {
    const sign = fils < 0 ? "-" : "";
    const abs = Math.abs(fils);
    return sign + Math.floor(abs / 1000) + "." + String(abs % 1000).padStart(3, "0");
  }
  // For amounts read on the page only ("1,234.500"); form values keep formatFils, which the server parses
  const showFils = fils => formatFils(fils).replace(/\B(?=(\d{3})+(?!\d))/g, ",");

  /* ---------- Requests with a retained idempotency key ---------- */
  const pending = new Map();
  function keyFor(data) {
    const signature = JSON.stringify(data);
    let entry = pending.get(data.operation);
    if (!entry || entry.signature !== signature) {
      const bytes = new Uint8Array(16);
      crypto.getRandomValues(bytes);
      entry = { signature, key: "reg-" + Array.from(bytes, b => b.toString(16).padStart(2, "0")).join("") };
      pending.set(data.operation, entry);
    }
    return entry.key;
  }
  async function send(data, mutating) {
    const body = mutating ? { ...data, idempotency_key: keyFor(data) } : data;
    const result = await postJson(API, body);
    if (result.ok && mutating) pending.delete(data.operation);
    return result;
  }
  function showError(box, code) {
    if (!box) return;
    box.textContent = errorMessage(code);
    box.hidden = false;
  }
  function busy(form, on) {
    form.querySelectorAll("button, input, textarea").forEach(el => { el.disabled = on; });
  }

  /* ---------- Small helpers ---------- */
  document.querySelectorAll("[data-fill]").forEach(button => {
    button.addEventListener("click", () => {
      const input = document.querySelector(button.dataset.fill);
      input.value = button.dataset.value;
      input.focus();
    });
  });
  document.querySelectorAll("[data-action='print-register']").forEach(button => button.addEventListener("click", () => window.print()));

  /* ---------- Open the register ---------- */
  const openForm = document.getElementById("reg-open-form");
  if (openForm) {
    openForm.addEventListener("submit", async event => {
      event.preventDefault();
      const errorBox = document.querySelector("[data-open-error]");
      errorBox.hidden = true;
      const amount = openForm.elements.opening_cash_bhd;
      if (parseBhd(amount.value) === null) {
        amount.setAttribute("aria-invalid", "true");
        amount.focus();
        return showError(errorBox, "VALIDATION");
      }
      amount.removeAttribute("aria-invalid");
      busy(openForm, true);
      const result = await send({ operation: "register_open", opening_cash_bhd: amount.value.trim(),
                                  opened_by_name: openForm.elements.opened_by_name.value.trim() }, true);
      if (result.ok) { window.location.href = "/register.php"; return; }
      busy(openForm, false);
      showError(errorBox, result.data.error);
    });
  }

  /* ---------- Shift duration (ticks every 30 s) ---------- */
  const status = document.querySelector("[data-live]");
  function durationText(fromIso) {
    const minutes = Math.max(0, Math.floor((Date.now() - new Date(fromIso).getTime()) / 60000));
    const h = Math.floor(minutes / 60), m = minutes % 60;
    return h > 0 ? tx(h + " س " + m + " د", h + " h " + m + " min") : tx(m + " د", m + " min");
  }

  /* ---------- Cash in / cash out (inline form, no pop-up) ---------- */
  const moveForm = document.getElementById("reg-move-form");
  if (moveForm) {
    const setKind = kind => {
      moveForm.elements.kind.value = kind;
      moveForm.querySelector("[data-move-title-in]").hidden = kind !== "cash_in";
      moveForm.querySelector("[data-move-title-out]").hidden = kind !== "cash_out";
      moveForm.dataset.kind = kind;
      document.querySelectorAll("[data-move]").forEach(b => b.setAttribute("aria-pressed", String(b.dataset.move === kind)));
    };
    document.querySelectorAll("[data-move]").forEach(button => button.addEventListener("click", () => {
      setKind(button.dataset.move);
      moveForm.hidden = false;
      moveForm.querySelector("[data-move-error]").hidden = true;
      moveForm.elements.amount_bhd.focus();
    }));
    moveForm.querySelector("[data-move-cancel]").addEventListener("click", () => {
      moveForm.hidden = true;
      moveForm.reset();
      document.querySelectorAll("[data-move]").forEach(b => b.setAttribute("aria-pressed", "false"));
    });
    moveForm.addEventListener("submit", async event => {
      event.preventDefault();
      const errorBox = moveForm.querySelector("[data-move-error]");
      errorBox.hidden = true;
      const amount = moveForm.elements.amount_bhd, reason = moveForm.elements.reason;
      const fils = parseBhd(amount.value);
      if (fils === null || fils <= 0) { amount.setAttribute("aria-invalid", "true"); amount.focus(); return showError(errorBox, "VALIDATION"); }
      amount.removeAttribute("aria-invalid");
      if (reason.value.trim() === "") { reason.setAttribute("aria-invalid", "true"); reason.focus(); return showError(errorBox, "VALIDATION"); }
      reason.removeAttribute("aria-invalid");
      busy(moveForm, true);
      const result = await send({ operation: "register_movement", kind: moveForm.elements.kind.value, amount_bhd: amount.value.trim(),
                                  reason: reason.value.trim(), entered_by_name: moveForm.elements.entered_by_name.value.trim() }, true);
      if (result.ok) { window.location.reload(); return; }
      busy(moveForm, false);
      showError(errorBox, result.data.error);
    });
  }

  /* ---------- Closing ---------- */
  const close = document.getElementById("close");
  const closeForm = document.getElementById("reg-close-form");
  if (close && closeForm) {
    const counted = closeForm.elements.counted_cash_bhd;
    const note = closeForm.elements.note;
    const denomInputs = Array.from(closeForm.querySelectorAll("[data-denom]"));
    const out = {
      expected: close.querySelector("[data-close-expected]"), counted: close.querySelector("[data-close-counted]"),
      diff: close.querySelector("[data-close-diff]"), result: close.querySelector("[data-close-result]"),
      error: close.querySelector("[data-close-error]"),
    };
    const money = fils => '<span class="ltr num">' + showFils(fils) + "</span>";

    function denominationTotal() {
      let total = 0, any = false;
      denomInputs.forEach(input => {
        const pieces = Math.max(0, Math.floor(Number(input.value) || 0));
        const sum = pieces * Number(input.dataset.denom);
        input.closest(".reg-denom").querySelector("[data-denom-sum]").textContent = showFils(sum);
        input.closest(".reg-denom").classList.toggle("has-value", pieces > 0);
        if (pieces > 0) any = true;
        total += sum;
      });
      return any ? total : null;
    }

    function refreshComparison() {
      const fromPieces = denominationTotal();
      if (fromPieces !== null) {
        counted.value = formatFils(fromPieces);
        counted.readOnly = true;
      } else {
        counted.readOnly = false;
      }
      const expected = Number(close.dataset.expected);
      out.expected.innerHTML = money(expected);
      const fils = parseBhd(counted.value);
      const row = close.querySelector(".reg-compare-diff");
      row.classList.remove("is-balanced", "is-shortage", "is-surplus");
      if (fils === null) {
        out.counted.textContent = "—"; out.diff.textContent = "—"; out.result.textContent = "";
        setNoteRequired(false);
        return null;
      }
      const diff = fils - expected;
      out.counted.innerHTML = money(fils);
      out.diff.innerHTML = '<span class="ltr num">' + (diff > 0 ? "+" : "") + showFils(diff) + "</span>";
      const kind = diff === 0 ? "balanced" : (diff < 0 ? "shortage" : "surplus");
      row.classList.add("is-" + kind);
      out.result.textContent = { balanced: tx("مطابق", "Balanced"), shortage: tx("عجز", "Shortage"), surplus: tx("زيادة", "Surplus") }[kind];
      setNoteRequired(diff !== 0);
      return diff;
    }
    function setNoteRequired(required) {
      close.querySelector("[data-note-optional]").hidden = required;
      close.querySelector("[data-note-required]").hidden = !required;
      note.required = required;
    }

    counted.addEventListener("input", refreshComparison);
    denomInputs.forEach(input => input.addEventListener("input", refreshComparison));
    document.addEventListener("languagechange", refreshComparison);

    const opener = document.querySelector("[data-close-open]");
    const showClose = () => {
      close.hidden = false;
      close.scrollIntoView({ behavior: "smooth", block: "start" });
      counted.focus({ preventScroll: true });
    };
    if (opener) opener.addEventListener("click", showClose);
    if (window.location.hash === "#close") showClose();
    const cancel = close.querySelector("[data-close-cancel]");
    if (cancel) cancel.addEventListener("click", () => { close.hidden = true; out.error.hidden = true; });

    closeForm.addEventListener("submit", async event => {
      event.preventDefault();
      out.error.hidden = true;
      const diff = refreshComparison();
      if (diff === null) { counted.setAttribute("aria-invalid", "true"); counted.focus(); return showError(out.error, "VALIDATION"); }
      counted.removeAttribute("aria-invalid");
      if (diff !== 0 && note.value.trim() === "") { note.setAttribute("aria-invalid", "true"); note.focus(); return showError(out.error, "REGISTER_NOTE_REQUIRED"); }
      note.removeAttribute("aria-invalid");
      const pieces = {};
      denomInputs.forEach(input => { const n = Math.floor(Number(input.value) || 0); if (n > 0) pieces[input.dataset.denom] = n; });
      const data = { operation: "register_close", session_id: Number(close.dataset.session), summary_key: close.dataset.key,
                     counted_cash_bhd: counted.value.trim(), note: note.value.trim(), counted_by_name: closeForm.elements.counted_by_name.value.trim() };
      if (Object.keys(pieces).length) data.denominations = pieces;
      const submit = close.querySelector("[data-close-submit]");
      submit.disabled = true;
      const result = await send(data, true);
      if (result.ok) { window.location.href = "/register.php?session=" + result.data.session_id + "&done=1"; return; }
      submit.disabled = false;
      showError(out.error, result.data.error);
      if (result.data.error === "REGISTER_CHANGED") await refreshFigures();   // new figures shown; the employee confirms again
    });
    refreshComparison();
  }

  /* ---------- Live figures while the session is open ---------- */
  async function refreshFigures() {
    if (!status) return;
    const result = await send({ operation: "register_status" }, false);
    if (!result.ok) return;
    const session = result.data.session;
    if (!session) { window.location.reload(); return; }   // closed from another tab
    const s = session.summary;
    s.refunds_all_fils = s.cash_refunds_fils + s.card_refunds_fils + s.bank_refunds_fils;
    document.querySelectorAll("[data-fig]").forEach(el => {
      const key = el.dataset.fig.replace(/_2$/, "");
      if (key in s) el.innerHTML = '<span class="ltr num">' + showFils(s[key]) + "</span>";
    });
    document.querySelectorAll("[data-fig-count]").forEach(el => {
      const key = el.dataset.figCount.replace(/_2$/, "");
      if (key in s) el.innerHTML = '(<span class="num">' + s[key] + "</span>)";
    });
    if (close && close.dataset.session === String(session.id)) {
      close.dataset.expected = String(s.expected_cash_fils);
      close.dataset.key = s.summary_key;
      if (closeForm) closeForm.dispatchEvent(new Event("input"));
      const counted = document.getElementById("reg-counted");
      if (counted) counted.dispatchEvent(new Event("input"));
    }
  }
  if (status) {
    const tick = () => { const d = status.querySelector("[data-duration]"); if (d) d.textContent = durationText(status.dataset.openedAt); };
    document.addEventListener("languagechange", tick);
    setInterval(() => { tick(); if (!document.hidden) refreshFigures(); }, 30000);
    document.addEventListener("visibilitychange", () => { if (!document.hidden) { tick(); refreshFigures(); } });
  }
})();
