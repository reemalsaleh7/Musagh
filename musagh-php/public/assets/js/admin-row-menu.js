/*
 * Admin tables: the row "more actions" menu (shared by admin-shops.php and admin-renewals.php).
 * Markup: .row-menu > button.row-menu-toggle[aria-haspopup=menu][aria-controls=ID] + .row-menu-list#ID[role=menu][hidden]
 * with [role=menuitem] buttons or links inside.
 */
/* ---------- Row "more actions" menu ----------
   A menu button (aria-haspopup="menu") per row. Keyboard: Enter / Space / ArrowDown open on the first item, ArrowUp on the
   last; ArrowUp / ArrowDown / Home / End move; Escape closes and returns to the button; Tab closes. The list is placed with
   position: fixed from the button's position (updated while scrolling), so the table's scrolling box and the panel edges never
   clip it, and it opens upwards when there is no room below. Choosing an item puts the focus back on the menu button first, so the confirmation
   dialog returns the focus there when it closes. */
(function () {
  let open = null;   // { toggle, list }

  function items(list) { return Array.from(list.querySelectorAll("[role=menuitem]")); }
  function place(toggle, list) {
    const box = toggle.getBoundingClientRect();
    list.style.position = "fixed";
    list.style.top = "0px"; list.style.left = "0px";
    const width = list.offsetWidth, height = list.offsetHeight, gap = 4, edge = 8;
    const rtl = getComputedStyle(toggle).direction === "rtl";
    // Align the menu's inline-end edge with the button's (left edge in Arabic, right edge in English), then keep it on screen
    let left = rtl ? box.left : box.right - width;
    left = Math.min(Math.max(edge, left), window.innerWidth - width - edge);
    let top = box.bottom + gap;
    if (top + height > window.innerHeight - edge && box.top - gap - height >= edge) top = box.top - gap - height;
    list.style.left = left + "px"; list.style.top = Math.max(edge, top) + "px";
  }
  function close(focusToggle) {
    if (!open) return;
    open.list.hidden = true;
    open.toggle.setAttribute("aria-expanded", "false");
    if (focusToggle) open.toggle.focus();
    open = null;
  }
  function show(toggle, which) {
    const list = document.getElementById(toggle.getAttribute("aria-controls"));
    if (!list) return;
    if (open && open.toggle !== toggle) close(false);
    list.hidden = false;
    toggle.setAttribute("aria-expanded", "true");
    open = { toggle: toggle, list: list };
    place(toggle, list);
    const all = items(list);
    if (all.length) all[which === "last" ? all.length - 1 : 0].focus();
  }

  document.addEventListener("click", function (event) {
    const toggle = event.target.closest(".row-menu-toggle");
    if (toggle) {
      if (open && open.toggle === toggle) close(true); else show(toggle, "first");
      return;
    }
    const item = event.target.closest("[role=menuitem]");
    if (item && open && open.list.contains(item)) { close(true); return; }   // the action itself runs in the row-button handler
    if (open && !open.list.contains(event.target)) close(false);
  }, true);

  document.addEventListener("keydown", function (event) {
    const toggle = event.target.closest && event.target.closest(".row-menu-toggle");
    if (toggle && ["ArrowDown", "ArrowUp"].includes(event.key)) {
      event.preventDefault();
      show(toggle, event.key === "ArrowUp" ? "last" : "first");
      return;
    }
    if (!open || !open.list.contains(event.target)) return;
    const all = items(open.list);
    const index = all.indexOf(event.target);
    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
      event.preventDefault();
      all[(index + (event.key === "ArrowDown" ? 1 : -1) + all.length) % all.length].focus();
    } else if (event.key === "Home" || event.key === "End") {
      event.preventDefault();
      all[event.key === "Home" ? 0 : all.length - 1].focus();
    } else if (event.key === "Escape") {
      event.preventDefault();
      close(true);
    } else if (event.key === "Tab") {
      close(false);
    }
  });
  window.addEventListener("resize", function () { close(false); });
  // While the page or the table scrolls the menu follows its button; it closes only when the button leaves the screen
  window.addEventListener("scroll", function (event) {
    if (!open || open.list.contains(event.target)) return;
    const box = open.toggle.getBoundingClientRect();
    if (box.bottom < 0 || box.top > window.innerHeight || box.right < 0 || box.left > window.innerWidth) close(false);
    else place(open.toggle, open.list);
  }, true);
})();
