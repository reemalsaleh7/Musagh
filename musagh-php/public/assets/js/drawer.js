/*
 * Side drawer for secondary details (shared). It shows part of an existing page, loaded with the same request the
 * full page would make (same server-side permission checks, no new data endpoint):
 *   <a href="/item.php?id=3" data-drawer=".item-layout" data-drawer-title="MS-1001">MS-1001</a>
 * A normal click opens the drawer; Ctrl / Cmd / Shift / middle click still opens the full page. Forms and scripts of
 * the loaded page are left out (the drawer is read-only); "Open full page" goes to the page itself.
 * Esc or the close button closes it and focus returns to the link that opened it.
 */
(() => {
  let drawer = null;
  let opener = null;

  function build() {
    drawer = document.createElement("dialog");
    drawer.className = "drawer";
    drawer.setAttribute("aria-labelledby", "drawer-title");
    drawer.innerHTML =
      '<div class="drawer-head"><h2 class="drawer-title" id="drawer-title"></h2>' +
      '<a class="button button-outline button-small drawer-full"></a>' +
      '<button type="button" class="button button-ghost button-icon drawer-close"></button></div>' +
      '<div class="drawer-body" tabindex="-1"></div>';
    const close = drawer.querySelector(".drawer-close");
    close.setAttribute("aria-label", tx("إغلاق", "Close"));
    close.innerHTML = '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round"/></svg>';
    close.addEventListener("click", () => drawer.close());
    drawer.addEventListener("click", event => { if (event.target === drawer) drawer.close(); });   // click on the backdrop
    drawer.addEventListener("close", () => { if (opener && opener.isConnected) opener.focus(); });
    document.body.append(drawer);
  }

  async function open(link) {
    if (!drawer) build();
    opener = link;
    const body = drawer.querySelector(".drawer-body");
    drawer.querySelector(".drawer-title").textContent = link.dataset.drawerTitle || link.textContent.trim();
    const full = drawer.querySelector(".drawer-full");
    full.href = link.href;
    full.textContent = tx("فتح الصفحة الكاملة", "Open full page");
    body.replaceChildren();
    body.setAttribute("aria-busy", "true");
    const loading = document.createElement("p");
    loading.className = "muted-text";
    loading.textContent = tx("جارٍ التحميل…", "Loading…");
    body.append(loading);
    if (!drawer.open) drawer.showModal();
    try {
      const response = await fetch(link.href, { credentials: "same-origin" });
      if (!response.ok) throw new Error(String(response.status));
      const page = new DOMParser().parseFromString(await response.text(), "text/html");
      const part = page.querySelector(link.dataset.drawer);
      if (!part) throw new Error("missing");
      part.querySelectorAll("form, script, input, dialog").forEach(el => el.remove());
      body.replaceChildren(document.importNode(part, true));
    } catch {
      const error = document.createElement("p");
      error.className = "msg";
      error.dataset.tone = "error";
      error.textContent = tx("تعذر تحميل التفاصيل. افتح الصفحة الكاملة.", "The details could not be loaded. Open the full page.");
      body.replaceChildren(error);
    }
    body.removeAttribute("aria-busy");
    body.focus();
  }

  document.addEventListener("click", event => {
    const link = event.target.closest && event.target.closest("a[data-drawer]");
    if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    open(link);
  });
})();
