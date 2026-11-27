/*
 * The bell (top bar) and the Support badge (menu): src/notifications.php + /api/notifications.php.
 *  - Counts refresh without reloading: a light GET every 30 s while the tab is visible, and at once when it comes back.
 *  - Opening the bell lists the latest items; it does NOT mark them read. Opening an item marks that one read on the
 *    server and goes to its page (the exact reply when it is a support reply). "Mark all as read" is explicit.
 *  - Escape closes the panel and returns focus to the bell; clicking outside closes it.
 */
(() => {
  const root = document.querySelector("[data-notice-bell]");
  if (!root) return;
  const button = root.querySelector(".notice-bell-button");
  const panel = root.querySelector("#notice-panel");
  const list = root.querySelector("[data-notice-list]");
  const count = root.querySelector("[data-notice-count]");
  const label = root.querySelector("[data-notice-label]");
  const support = document.getElementById("sidebar-support-unread");
  const pending = document.getElementById("sidebar-pending-approvals");
  const registers = document.getElementById("sidebar-pending-registers");
  const POLL_MS = 30000;

  function showCounts(data) {
    const n = Number(data.unread || 0);
    count.hidden = n === 0;
    count.textContent = n > 99 ? "99+" : String(n);
    label.textContent = tx("الإشعارات", "Notifications") + (n > 0 ? " (" + n + ")" : "");
    if (support) {
      const s = Number(data.support || 0);
      support.hidden = s === 0;
      support.querySelector("[data-count]").textContent = String(s);
    }
    if (pending && data.pending !== undefined) {
      const p = Number(data.pending || 0);
      pending.hidden = p === 0;
      pending.firstChild.nodeValue = String(p);   // the number, then a screen-reader label
    }
    if (registers && data.registers !== undefined) {
      const r = Number(data.registers || 0);
      registers.hidden = r === 0;
      registers.firstChild.nodeValue = String(r);
    }
  }
  const time = iso => new Intl.DateTimeFormat("en-GB", { dateStyle: "short", timeStyle: "short", hour12: false, timeZone: "Asia/Bahrain" }).format(new Date(iso));

  function render(items) {
    list.replaceChildren();
    if (!items.length) {
      const li = document.createElement("li");
      li.className = "notice-empty";
      li.textContent = tx("لا توجد إشعارات.", "No notifications.");
      list.append(li);
      return;
    }
    items.forEach(item => {
      const li = document.createElement("li");
      const b = document.createElement("button");
      b.type = "button";
      b.className = "notice-item" + (item.read ? "" : " is-unread");
      b.dataset.kind = item.kind;
      const title = document.createElement("span"); title.className = "notice-title"; title.textContent = tx(item.title_ar, item.title_en);
      const body = document.createElement("span"); body.className = "notice-body"; body.dir = "auto"; body.textContent = item.body || "";
      const when = document.createElement("span"); when.className = "notice-time num"; when.dir = "ltr"; when.textContent = time(item.created_at);
      const place = [item.shop, item.branch].filter(Boolean).map(pair => tx(pair[0], pair[1])).join(" · ");
      const where = document.createElement("span"); where.className = "notice-where"; where.textContent = place;
      if (!item.read) {
        const dot = document.createElement("span"); dot.className = "visually-hidden"; dot.textContent = tx("غير مقروء: ", "Unread: ");
        b.append(dot);
      }
      b.append(title);
      if (item.body) b.append(body);
      const meta = document.createElement("span"); meta.className = "notice-meta";
      if (place) meta.append(where);
      meta.append(when);
      b.append(meta);
      b.addEventListener("click", async () => {
        b.disabled = true;
        const result = await postJson("/api/notifications.php", { action: "read", id: item.id });
        if (result.ok) { showCounts(result.data); window.location.href = result.data.link; }
        else b.disabled = false;
      });
      li.append(b);
      list.append(li);
    });
  }

  async function refresh(withList) {
    const result = await getJson("/api/notifications.php" + (withList ? "?list=1" : ""));
    if (!result.ok) return;
    showCounts(result.data);
    if (withList) render(result.data.items || []);
  }
  function open(show) {
    panel.hidden = !show;
    button.setAttribute("aria-expanded", String(show));
    if (show) {
      list.replaceChildren(Object.assign(document.createElement("li"), { className: "notice-empty", textContent: tx("جارٍ التحميل…", "Loading…") }));
      refresh(true);
    }
  }
  button.addEventListener("click", () => open(panel.hidden));
  root.querySelector("[data-notice-read-all]").addEventListener("click", async () => {
    const result = await postJson("/api/notifications.php", { action: "read_all" });
    if (result.ok) { showCounts(result.data); refresh(true); }
  });
  document.addEventListener("click", event => { if (!panel.hidden && !root.contains(event.target)) open(false); });
  root.addEventListener("keydown", event => { if (event.key === "Escape" && !panel.hidden) { open(false); button.focus(); } });

  setInterval(() => { if (!document.hidden) refresh(!panel.hidden); }, POLL_MS);
  document.addEventListener("visibilitychange", () => { if (!document.hidden) refresh(!panel.hidden); });
  window.addEventListener("focus", () => refresh(!panel.hidden));
  window.addEventListener("pageshow", event => { if (event.persisted) refresh(!panel.hidden); });   // back / forward cache
})();
