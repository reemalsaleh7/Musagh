/*
 * Shared behaviour for signed-in pages:
 *   - sidebar: collapse on desktop (remembered in a cookie), slide-in menu on phones/tablets
 *   - manager's active-branch selector
 *   - toast messages, dialogs and form helpers used by the page scripts
 */

/* ---------- Sidebar ---------- */

function toggleSidebar() {
  const collapsed = document.body.classList.toggle("sidebar-collapsed");
  document.cookie = "musagh_sidebar=" + (collapsed ? "collapsed" : "expanded") + "; path=/; max-age=31536000; SameSite=Lax";
}

/* Phones / tablets: the sidebar is a drawer. Opening moves the focus into it; Escape or the backdrop closes it and the
   focus returns to the menu button; Tab stays inside while it is open. */
function openMenu() {
  document.body.classList.add("menu-open");
  document.querySelectorAll("[data-action='open-menu']").forEach(function (b) { b.setAttribute("aria-expanded", "true"); });
  const first = document.querySelector(".sidebar a, .sidebar button");
  if (first) first.focus();
}

function closeMenu() {
  if (!document.body.classList.contains("menu-open")) return;
  document.body.classList.remove("menu-open");
  document.querySelectorAll("[data-action='open-menu']").forEach(function (b) { b.setAttribute("aria-expanded", "false"); });
  const opener = document.querySelector("[data-action='open-menu']");
  if (opener && opener.offsetParent !== null) opener.focus();
}

/* ---------- Active branch (managers) ---------- */

/*
 * The manager's branch scope (src/branch_scope.php). Choosing a branch (or "All branches") saves it on the server, then
 * reloads the page WITHOUT any ?branch= / ?page= in the address, so the page, its filters and its links all follow the
 * new scope. While saving: a light "Updating…" state; on failure: a clear message and the previous choice is restored.
 * Quick changes (arrow keys) wait 300 ms; only the LATEST choice is applied, an older answer is ignored.
 */
let branchScopeRequest = 0;
let branchScopeTimer = null;
function chooseBranch(event) {
  const select = event.target;
  const label = select.closest("[data-branch-scope]");
  const status = label && label.querySelector(".branch-scope-status");
  if (!select.dataset.saved) select.dataset.saved = select.querySelector("option[selected]") ? select.querySelector("option[selected]").value : select.value;
  clearTimeout(branchScopeTimer);
  branchScopeTimer = setTimeout(async () => {
    const mine = ++branchScopeRequest;
    if (label) label.classList.add("is-loading");
    select.setAttribute("aria-busy", "true");
    if (status) status.textContent = tx("جارٍ التحديث…", "Updating…");
    document.body.classList.add("is-switching-branch");
    const result = await postJson("/api/set-active-branch.php", { branch_id: select.value });
    if (mine !== branchScopeRequest) return;   // a newer choice was made meanwhile
    if (result.ok) {
      const url = new URL(window.location.href);
      url.searchParams.delete("branch");
      url.searchParams.delete("page");
      window.location.replace(url.toString());
      return;
    }
    document.body.classList.remove("is-switching-branch");
    if (label) label.classList.remove("is-loading");
    select.removeAttribute("aria-busy");
    select.value = select.dataset.saved;
    if (status) status.textContent = "";
    showToast(tx("تعذر تغيير الفرع. لم يتغير شيء، حاول مرة أخرى.", "The branch could not be changed. Nothing changed; please try again.")
      + (result.data && result.data.error ? " (" + errorMessage(result.data.error) + ")" : ""), "error");
  }, 300);
}

/* ---------- Toast messages ---------- */

/**
 * Shows a short message for 4 seconds.
 * The same notice is never shown twice: a toast with the same text, or with the same
 * group name (optional third argument, e.g. "review-check"), replaces the one already shown.
 */
function showToast(message, type, group) {
  const area = document.getElementById("toast-area");
  area.querySelectorAll(".toast").forEach(function (oldToast) {
    if (oldToast.textContent === message || (group && oldToast.dataset.group === group)) oldToast.remove();
  });
  const toast = document.createElement("div");
  toast.className = "toast toast-" + (type || "success");
  toast.textContent = message;
  if (group) toast.dataset.group = group;
  area.appendChild(toast);
  setTimeout(function () { toast.remove(); }, 4000);
}

/* ---------- Dialogs (<dialog> elements) ---------- */

function openDialog(dialogId) {
  const dialog = document.getElementById(dialogId);
  clearFieldErrors(dialog);
  dialog.showModal();
}

function closeDialog(element) {
  element.closest("dialog").close();
}

/* ---------- Forms ---------- */

/** Reads every named field of a form into an object (checkboxes become true/false). */
function readForm(form) {
  const values = {};
  form.querySelectorAll("[name]").forEach(function (field) {
    values[field.name] = field.type === "checkbox" ? field.checked : field.value.trim();
  });
  return values;
}

/** Fills a form from an object (used to open the edit dialog with current values). */
function fillForm(form, values) {
  form.querySelectorAll("[name]").forEach(function (field) {
    const value = values[field.name];
    if (field.type === "checkbox") {
      field.checked = value === true;
    } else {
      field.value = value === undefined || value === null ? "" : value;
    }
  });
}

function clearFieldErrors(container) {
  container.querySelectorAll(".field-error").forEach(function (element) { element.textContent = ""; });
  container.querySelectorAll("[aria-invalid]").forEach(function (element) { element.removeAttribute("aria-invalid"); });
}

/** Shows the server's error code for each field under the matching input. */
function showFieldErrors(form, fieldErrors) {
  clearFieldErrors(form);
  for (const fieldName in fieldErrors) {
    const input = form.querySelector("[name='" + fieldName + "']");
    if (!input) continue;
    input.setAttribute("aria-invalid", "true");
    const errorElement = input.closest(".form-field").querySelector(".field-error");
    if (errorElement) errorElement.textContent = t("field." + fieldErrors[fieldName]);
  }
}

/**
 * Sends a form to an API endpoint. On success calls onSuccess(data);
 * on failure shows field errors or a toast.
 */
async function submitForm(form, url, extraValues, onSuccess) {
  const button = form.querySelector("[type='submit']");
  if (button) button.disabled = true;
  const result = await postJson(url, Object.assign(readForm(form), extraValues || {}));
  if (button) button.disabled = false;

  if (result.ok) {
    onSuccess(result.data);
    return;
  }
  if (result.data.fields) {
    showFieldErrors(form, result.data.fields);
  }
  showToast(errorMessage(result.data.error), "error");
}

/** Copies text to the clipboard and confirms with a toast. */
async function copyText(text) {
  try {
    await navigator.clipboard.writeText(text);
    showToast(tx("تم النسخ", "Copied"));
  } catch {
    window.prompt(tx("انسخ الرابط:", "Copy the link:"), text);
  }
}

/* ---------- Invitations (activation links) ---------- */

/**
 * Shows the "Invitation sent" dialog. In local development the server also returns the
 * activation link (emails are only saved to storage/outbox), so it is shown with a copy button.
 * The page reloads when the dialog is closed, to show the updated lists.
 */
function showActivationResult(developmentLink) {
  const dialog = document.getElementById("activation-result-dialog");
  const linkBox = document.getElementById("development-link-box");
  linkBox.hidden = !developmentLink;
  document.getElementById("development-link-text").textContent = developmentLink || "";
  document.getElementById("copy-development-link").onclick = function () { copyText(developmentLink); };
  document.getElementById("activation-result-done").onclick = function () { window.location.reload(); };
  dialog.addEventListener("close", function () { window.location.reload(); });
  dialog.showModal();
}

/** Buttons with data-action="resend-activation" data-account-id="12". */
async function resendActivation(button) {
  button.disabled = true;
  const result = await postJson("/api/resend-activation.php", { account_id: button.dataset.accountId });
  button.disabled = false;
  if (result.ok) {
    showActivationResult(result.data.development_activation_link);
  } else {
    showToast(errorMessage(result.data.error), "error");
  }
}

/* ---------- Wire up the layout ---------- */

document.addEventListener("DOMContentLoaded", function () {
  document.querySelectorAll("[data-action='toggle-sidebar']").forEach(function (b) { b.addEventListener("click", toggleSidebar); });
  document.querySelectorAll("[data-action='open-menu']").forEach(function (b) { b.addEventListener("click", openMenu); });
  document.querySelectorAll("[data-action='close-menu']").forEach(function (b) { b.addEventListener("click", closeMenu); });
  document.querySelectorAll("[data-action='choose-branch']").forEach(function (s) { s.addEventListener("change", chooseBranch); });
  document.querySelectorAll("[data-action='close-dialog']").forEach(function (b) {
    b.addEventListener("click", function () { closeDialog(b); });
  });
  document.querySelectorAll("[data-action='copy']").forEach(function (b) {
    b.addEventListener("click", function () { copyText(b.dataset.copy); });
  });
  document.querySelectorAll("[data-action='resend-activation']").forEach(function (b) {
    b.addEventListener("click", function () { resendActivation(b); });
  });

  // Side drawers (<dialog class="drawer">): any [data-open-drawer="id"] opens one; the close button / Escape closes it
  // and the focus returns to the button that opened it (native modal dialog).
  document.addEventListener("click", function (event) {
    const opener = event.target.closest("[data-open-drawer]");
    if (!opener) return;
    const drawer = document.getElementById(opener.dataset.openDrawer);
    if (drawer && typeof drawer.showModal === "function") { drawer.showModal(); opener.setAttribute("aria-expanded", "true");
      drawer.addEventListener("close", function () { opener.setAttribute("aria-expanded", "false"); }, { once: true }); }
  });
  document.addEventListener("click", function (event) {
    const drawer = event.target.matches && event.target.matches("dialog.drawer[open]") ? event.target : null;
    if (drawer) drawer.close();   // a click on the backdrop
  });

  // Close the account menu when clicking elsewhere or pressing Escape
  document.addEventListener("click", function (event) {
    document.querySelectorAll("details.account-menu[open]").forEach(function (menu) {
      if (!menu.contains(event.target)) menu.removeAttribute("open");
    });
  });
  document.addEventListener("keydown", function (event) {
    if (event.key === "Tab" && document.body.classList.contains("menu-open")) {
      const items = Array.from(document.querySelectorAll(".sidebar a, .sidebar button")).filter(function (e) { return e.offsetParent !== null; });
      if (items.length > 0) {
        const first = items[0], last = items[items.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        else if (!document.querySelector(".sidebar").contains(document.activeElement)) { event.preventDefault(); first.focus(); }
      }
    }
    if (event.key === "Escape") {
      closeMenu();
      document.querySelectorAll("details.account-menu[open]").forEach(function (menu) { menu.removeAttribute("open"); });
    }
  });
});

/* ---------- Shop / branch logo visibility ----------
 * The logo is shown directly on the frame colour (no white box). Only when a logo WITH transparency would not be
 * visible on that colour (e.g. a dark logo on a dark frame) does it get a soft backing that hugs the image: white for a
 * dark logo, near-black for a light one. A logo without transparency keeps its own background as designed. The logo
 * itself is never recoloured. MusaghLogo.refresh() runs again when the theme preview changes the frame colour. */
window.MusaghLogo = (function () {
  const cache = new Map();
  const lum = function (c) {
    const v = c.map(function (x) { x /= 255; return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4); });
    return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2];
  };
  const contrast = function (a, b) { return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05); };
  function analyse(img) {
    if (cache.has(img.currentSrc || img.src)) return cache.get(img.currentSrc || img.src);
    const size = 64, scale = Math.min(1, size / Math.max(img.naturalWidth, img.naturalHeight));
    const w = Math.max(1, Math.round(img.naturalWidth * scale)), h = Math.max(1, Math.round(img.naturalHeight * scale));
    const canvas = document.createElement("canvas"); canvas.width = w; canvas.height = h;
    const ctx = canvas.getContext("2d", { willReadFrequently: true });
    ctx.drawImage(img, 0, 0, w, h);
    const data = ctx.getImageData(0, 0, w, h).data, lums = [];
    let clear = 0;
    for (let i = 0; i < data.length; i += 4) {
      if (data[i + 3] < 128) { clear++; continue; }
      lums.push(lum([data[i], data[i + 1], data[i + 2]]));
    }
    const result = { transparent: clear / (w * h) >= 0.02, lums: lums };
    cache.set(img.currentSrc || img.src, result);
    return result;
  }
  function backgroundOf(el) {
    for (let e = el; e; e = e.parentElement) {
      const m = (getComputedStyle(e).backgroundColor.match(/[\d.]+/g) || []).map(Number);
      if (m.length >= 3 && (m.length < 4 || m[3] > 0.5)) return m.slice(0, 3);
    }
    return [255, 255, 255];
  }
  function check(box) {
    const img = box.querySelector("img");
    if (!img || !img.getAttribute("src")) return;
    if (!img.complete || img.naturalWidth === 0) { img.addEventListener("load", function () { check(box); }, { once: true }); return; }
    let info;
    try { info = analyse(img); } catch (e) { return; }   // unreadable image: leave it as it is
    let needs = false, dark = true;
    if (info.transparent && info.lums.length) {
      const bg = lum(backgroundOf(box.parentElement));
      const visible = info.lums.filter(function (l) { return contrast(l, bg) >= 2; }).length / info.lums.length;
      needs = visible < 0.5;
      dark = info.lums.reduce(function (a, b) { return a + b; }, 0) / info.lums.length < 0.4;
    }
    box.classList.toggle("needs-backing", needs);
    box.classList.toggle("is-opaque", !info.transparent);   // its own background: shown as a card with soft corners (ui.css)
    if (needs) box.style.setProperty("--logo-backing", dark ? "#ffffff" : "#111827"); else box.style.removeProperty("--logo-backing");
  }
  function refresh() { document.querySelectorAll("[data-logo-visibility]").forEach(check); }
  document.addEventListener("DOMContentLoaded", refresh);
  return { refresh: refresh, check: check };
})();

/* ---------- Long menus: the current item in view, and a fade where more items are hidden (ui.css) ---------- */
(() => {
  const nav = document.querySelector(".sidebar-nav");
  if (!nav) return;
  const mark = () => {
    const above = nav.scrollTop > 2, below = nav.scrollTop + nav.clientHeight < nav.scrollHeight - 2;
    if (above || below) nav.dataset.more = above && below ? "both" : above ? "above" : "below";
    else delete nav.dataset.more;
  };
  const current = nav.querySelector(".is-current");
  if (current && nav.scrollHeight > nav.clientHeight) {
    const top = current.offsetTop - nav.offsetTop, bottom = top + current.offsetHeight;
    if (top < nav.scrollTop || bottom > nav.scrollTop + nav.clientHeight) nav.scrollTop = top - (nav.clientHeight - current.offsetHeight) / 2;
  }
  mark();
  nav.addEventListener("scroll", mark, { passive: true });
  window.addEventListener("resize", mark);
})();
