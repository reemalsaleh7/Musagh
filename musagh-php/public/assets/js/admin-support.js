/*
 * Support inbox (platform administrator): list + conversation on one page.
 *
 * - Status tabs and sort apply at once; the search after 300 ms. Only the list (and the tab counts) is replaced
 *   (?partial=list); older answers never replace newer ones. Filters use replaceState; opening a ticket uses pushState,
 *   so the browser's Back returns to the previous ticket / the list (popstate reloads both panes from the URL).
 * - Opening a ticket loads the conversation pane (?partial=ticket). On narrow screens the list and the conversation
 *   are shown one at a time, with a "Tickets" back button.
 * - Replying and changing the status are two separate, explicit actions (a reply never changes the status). The server
 *   checks everything; success is shown only after it saved, by reloading the pane from the server. A failure keeps the
 *   text. Each button is disabled while its request runs. Closing (final) needs a second, explicit confirmation.
 * - Drafts are kept per ticket while switching (and in sessionStorage for this tab); leaving the page with unsent
 *   text asks first.
 */
(function () {
  const inbox = document.getElementById("support-inbox");
  if (!inbox || !window.fetch) return;
  const form = document.getElementById("ticket-filters");
  const list = document.getElementById("inbox-list");
  const tabs = document.getElementById("status-tabs");
  const pane = document.getElementById("conversation-pane");
  const errorBox = document.getElementById("inbox-error");
  const search = form.elements.q;
  const DRAFT_KEY = "musagh_support_drafts";
  form.classList.add("is-live");

  /* ---------- Drafts ---------- */
  let drafts = {};
  try { drafts = JSON.parse(sessionStorage.getItem(DRAFT_KEY) || "{}") || {}; } catch (error) { drafts = {}; }
  function saveDrafts() { try { sessionStorage.setItem(DRAFT_KEY, JSON.stringify(drafts)); } catch (error) { /* kept in memory only */ } }
  function rememberDraft() {
    const box = document.getElementById("reply-message");
    const article = pane.querySelector("[data-ticket-id]");
    if (!box || !article) return;
    const id = article.dataset.ticketId;
    if (box.value.trim() === "") delete drafts[id]; else drafts[id] = box.value;
    saveDrafts();
  }
  const hasUnsent = () => Object.keys(drafts).some(id => (drafts[id] || "").trim() !== "");
  window.addEventListener("beforeunload", function (event) {
    rememberDraft();
    if (!hasUnsent()) return;
    event.preventDefault();
    event.returnValue = "";
  });

  /* ---------- URL state ---------- */
  function state() {
    const p = new URLSearchParams(window.location.search);
    return { q: p.get("q") || "", status: p.get("status") || "", sort: p.get("sort") || "updated", page: parseInt(p.get("page") || "1", 10) || 1, ticket: p.get("ticket") || "" };
  }
  function urlFor(s) {
    const p = new URLSearchParams();
    if (s.q) p.set("q", s.q);
    if (s.status) p.set("status", s.status);
    if (s.sort && s.sort !== "updated") p.set("sort", s.sort);
    if (s.page > 1) p.set("page", String(s.page));
    if (s.ticket) p.set("ticket", s.ticket);
    const query = p.toString();
    return "/admin-support.php" + (query ? "?" + query : "");
  }

  /* ---------- List ---------- */
  let listSeq = 0, listController = null, timer = null;
  async function loadList(s) {
    const mine = ++listSeq;
    if (listController) listController.abort();
    listController = new AbortController();
    list.classList.add("is-loading"); list.setAttribute("aria-busy", "true");
    errorBox.hidden = true;
    try {
      const p = new URLSearchParams(urlFor(s).split("?")[1] || "");
      p.set("partial", "list");
      const response = await fetch("/admin-support.php?" + p.toString(), { credentials: "same-origin", headers: { Accept: "application/json" }, signal: listController.signal });
      if (!response.ok) throw new Error("HTTP " + response.status);
      const data = await response.json();
      if (mine !== listSeq) return;   // a newer request was sent
      tabs.innerHTML = data.tabs;
      list.innerHTML = data.list;
    } catch (error) {
      if (error.name === "AbortError" || mine !== listSeq) return;
      errorBox.hidden = false;
    } finally {
      if (mine === listSeq) { list.classList.remove("is-loading"); list.removeAttribute("aria-busy"); }
    }
  }
  function applyFilters(changes) {
    const s = Object.assign(state(), changes, { page: changes.page || 1 });
    history.replaceState({ support: true }, "", urlFor(s));
    loadList(s);
  }
  search.addEventListener("input", () => { clearTimeout(timer); timer = setTimeout(() => applyFilters({ q: search.value.trim() }), 300); });
  form.elements.sort.addEventListener("change", () => applyFilters({ sort: form.elements.sort.value }));
  form.addEventListener("submit", event => { event.preventDefault(); clearTimeout(timer); applyFilters({ q: search.value.trim() }); });
  tabs.addEventListener("click", function (event) {
    const tab = event.target.closest("[data-status-tab]");
    if (!tab) return;
    event.preventDefault();
    form.elements.status.value = tab.dataset.statusTab;
    applyFilters({ status: tab.dataset.statusTab });
  });
  list.addEventListener("click", function (event) {
    const pageLink = event.target.closest("a[data-page]");
    if (pageLink) {
      event.preventDefault();
      const s = Object.assign(state(), { page: parseInt(pageLink.dataset.page, 10) || 1 });
      history.replaceState({ support: true }, "", urlFor(s));
      loadList(s).then(() => list.scrollTo ? list.scrollTo({ top: 0 }) : null);
      return;
    }
    const link = event.target.closest("a[data-ticket-id]");
    if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) return;
    event.preventDefault();
    openTicket(link.dataset.ticketId, true);
  });
  // Arrow keys move between tickets in the list
  list.addEventListener("keydown", function (event) {
    if (event.key !== "ArrowDown" && event.key !== "ArrowUp") return;
    const links = Array.from(list.querySelectorAll("a[data-ticket-id]"));
    const index = links.indexOf(document.activeElement);
    if (index === -1) return;
    event.preventDefault();
    const next = links[index + (event.key === "ArrowDown" ? 1 : -1)];
    if (next) next.focus();
  });

  /* ---------- Conversation ---------- */
  let paneSeq = 0, paneController = null;
  function markSelected(id) {
    list.querySelectorAll(".ticket-item").forEach(item => {
      const on = item.dataset.ticketRow === String(id);
      item.classList.toggle("is-selected", on);
      const a = item.querySelector("a[data-ticket-id]");
      if (on) a.setAttribute("aria-current", "true"); else a.removeAttribute("aria-current");
    });
    inbox.classList.toggle("has-selection", !!id);
  }
  async function loadPane(id, saved, focusTitle) {
    const mine = ++paneSeq;
    if (paneController) paneController.abort();
    paneController = new AbortController();
    pane.setAttribute("aria-busy", "true"); pane.classList.add("is-loading");
    try {
      const p = new URLSearchParams({ partial: "ticket" });
      if (id) p.set("ticket", id);
      if (saved) p.set("saved", saved);
      const s = state();
      ["q", "status"].forEach(k => { if (s[k]) p.set(k, s[k]); });
      if (s.sort !== "updated") p.set("sort", s.sort);
      if (s.page > 1) p.set("page", String(s.page));
      const response = await fetch("/admin-support.php?" + p.toString(), { credentials: "same-origin", headers: { Accept: "application/json" }, signal: paneController.signal });
      if (!response.ok) throw new Error("HTTP " + response.status);
      const data = await response.json();
      if (mine !== paneSeq) return false;
      pane.innerHTML = data.html;
      setupPane();
      if (focusTitle) { const title = document.getElementById("conversation-title"); if (title) title.focus({ preventScroll: false }); }
      return true;
    } catch (error) {
      if (error.name === "AbortError" || mine !== paneSeq) return false;
      errorBox.hidden = false;
      return false;
    } finally {
      if (mine === paneSeq) { pane.removeAttribute("aria-busy"); pane.classList.remove("is-loading"); }
    }
  }
  async function openTicket(id, push) {
    rememberDraft();
    const s = Object.assign(state(), { ticket: String(id) });
    if (push) history.pushState({ support: true }, "", urlFor(s));
    markSelected(id);
    await loadPane(id, "", true);
  }
  function backToList(push) {
    rememberDraft();
    const s = Object.assign(state(), { ticket: "" });
    if (push) history.pushState({ support: true }, "", urlFor(s));
    const selectedId = pane.querySelector("[data-ticket-id]") ? pane.querySelector("[data-ticket-id]").dataset.ticketId : null;
    markSelected(null);
    loadPane(null, "", false);
    const link = selectedId && list.querySelector("a[data-ticket-id='" + selectedId + "']");
    if (link) link.focus(); else search.focus();
  }
  window.addEventListener("popstate", function () {
    rememberDraft();
    const s = state();
    search.value = s.q; form.elements.sort.value = s.sort; form.elements.status.value = s.status;
    loadList(s);
    markSelected(s.ticket || null);
    loadPane(s.ticket || null, "", false);
  });

  /* ---------- Reply and status inside the pane ---------- */
  function paneMessage(tone, ar, en) {
    const box = document.getElementById("composer-message");
    if (!box) return;
    box.dataset.tone = tone;
    box.setAttribute("role", tone === "error" ? "alert" : "status");
    const span = document.createElement("span");
    span.dataset.ar = ar; span.dataset.en = en; span.textContent = tx(ar, en);
    box.replaceChildren(span);
    box.hidden = false;
  }
  async function afterSave(id, kind) {
    // Success is shown only from the server's fresh copy of the ticket (its note comes with ?saved=)
    if (kind === "reply") { delete drafts[id]; saveDrafts(); }   // a status change keeps an unsent reply as a draft
    await loadPane(id, kind, false);
    loadList(state());
    const note = pane.querySelector(".conversation-note");
    if (note) note.scrollIntoView({ block: "nearest" });
  }
  function setupPane() {
    const article = pane.querySelector("[data-ticket-id]");
    const back = pane.querySelector("[data-action='back-to-list']");
    if (back) back.addEventListener("click", event => { event.preventDefault(); backToList(true); });
    if (!article) return;
    const id = article.dataset.ticketId;
    const conversation = pane.querySelector(".conversation");
    if (conversation) conversation.scrollTop = conversation.scrollHeight;   // the latest message in view
    const reply = document.getElementById("reply-form");
    if (reply) {
      const box = reply.elements.message;
      const count = document.getElementById("reply-count");
      const max = parseInt(box.getAttribute("maxlength"), 10) || 2000;
      const updateCount = () => { count.textContent = box.value.length > max * 0.8 ? box.value.length + " / " + max : ""; };
      if (drafts[id]) box.value = drafts[id];
      updateCount();
      box.addEventListener("input", () => { rememberDraft(); updateCount(); reply.querySelector(".field-error").textContent = ""; box.removeAttribute("aria-invalid"); });
      box.addEventListener("keydown", event => { if (event.key === "Enter" && (event.ctrlKey || event.metaKey)) { event.preventDefault(); reply.requestSubmit(); } });
      reply.addEventListener("submit", async function (event) {
        event.preventDefault();
        const button = document.getElementById("reply-send");
        if (button.disabled) return;
        if (box.value.trim() === "") {
          reply.querySelector(".field-error").textContent = t("field.required");
          box.setAttribute("aria-invalid", "true"); box.focus();
          return;
        }
        button.disabled = true; button.setAttribute("aria-busy", "true");
        const result = await postJson("/api/admin/support-reply.php", { ticket_id: id, message: box.value });
        button.disabled = false; button.removeAttribute("aria-busy");
        if (!result.ok) {
          if (result.data && result.data.fields && result.data.fields.message) {
            reply.querySelector(".field-error").textContent = t("field." + result.data.fields.message);
            box.setAttribute("aria-invalid", "true");
          }
          const why = errorMessage(result.data && result.data.error);
          paneMessage("error", "لم يُرسل الرد، وبقي نصّه كما هو. " + why, "The reply was not sent; its text is kept. " + why);
          box.focus();
          return;   // the text stays for a retry
        }
        await afterSave(id, "reply");
      });
    }
    const status = document.getElementById("status-form");
    if (status) {
      const select = status.elements.status;
      const submit = document.getElementById("status-submit");
      const finalNote = document.getElementById("status-final-note");
      let confirmClose = false;
      const resetConfirm = () => {
        confirmClose = false;
        if (finalNote) finalNote.hidden = true;
        submit.classList.remove("button-danger");
        submit.textContent = tx("تحديث الحالة", "Update status");
      };
      select.addEventListener("change", resetConfirm);
      status.addEventListener("submit", async function (event) {
        event.preventDefault();
        if (submit.disabled) return;
        if (select.value === "closed" && !confirmClose) {
          // Closing is final: ask for a second, explicit press
          confirmClose = true;
          finalNote.hidden = false;
          submit.classList.add("button-danger");
          submit.textContent = tx("تأكيد الإغلاق", "Confirm closing");
          submit.focus();
          return;
        }
        submit.disabled = true;
        const result = await postJson("/api/admin/support-status.php", { ticket_id: id, status: select.value });
        submit.disabled = false;
        if (!result.ok) {
          resetConfirm();
          const why = errorMessage(result.data && result.data.error);
          paneMessage("error", "لم تتغير الحالة. " + why, "The status did not change. " + why);
          return;
        }
        rememberDraft();   // an unsent reply in the box stays as a draft
        await afterSave(id, "status");
      });
    }
  }

  // On load: keep any draft of the open ticket, and move the latest message into view
  setupPane();
  if (state().ticket) markSelected(state().ticket);
})();
