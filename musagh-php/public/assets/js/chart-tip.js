/*
 * One tooltip for every chart mark with data-tip (dashboard and reports): on hover and on keyboard focus; Escape or
 * scrolling hides it. On touch, the first tap on a linked mark shows its details and a second tap opens the link.
 */
window.chartTip = (() => {
  const tip = document.createElement("div");
  tip.className = "chart-tip";
  tip.setAttribute("role", "tooltip");
  tip.hidden = true;
  document.body.append(tip);
  let owner = null;
  function show(el) {
    owner = el;
    tip.textContent = el.dataset.tip;
    tip.hidden = false;
    const r = el.getBoundingClientRect();
    const t = tip.getBoundingClientRect();
    const left = Math.min(window.innerWidth - t.width - 8, Math.max(8, r.left + r.width / 2 - t.width / 2));
    const top = r.top - t.height - 8 < 8 ? r.bottom + 8 : r.top - t.height - 8;
    tip.style.left = left + window.scrollX + "px";
    tip.style.top = top + window.scrollY + "px";
  }
  function hide() { tip.hidden = true; owner = null; }
  document.addEventListener("pointerover", e => { const el = e.target.closest && e.target.closest("[data-tip]"); if (el && e.pointerType !== "touch") show(el); });
  document.addEventListener("pointerout", e => { const el = e.target.closest && e.target.closest("[data-tip]"); if (el && !el.contains(e.relatedTarget)) hide(); });
  document.addEventListener("focusin", e => { const el = e.target.closest && e.target.closest("[data-tip]"); if (el) show(el); else hide(); });
  document.addEventListener("focusout", hide);
  document.addEventListener("keydown", e => { if (e.key === "Escape") hide(); });
  window.addEventListener("scroll", hide, { passive: true });
  // Touch: the first tap on a mark shows its details, a second tap on the same mark follows the link
  let armed = null;
  document.addEventListener("click", e => {
    const el = e.target.closest && e.target.closest("a[data-tip]");
    if (!el || !window.matchMedia("(hover: none)").matches) return;
    if (armed !== el) { e.preventDefault(); armed = el; show(el); }
  });
  return { show, hide, get owner() { return owner; } };
})();

