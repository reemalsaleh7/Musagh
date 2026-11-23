/*
 * Customer display window (read-only).
 *
 * Token: arrives once in the URL fragment (#t=...), is kept in sessionStorage (this window only, so a
 * refresh keeps working) and removed from the address bar. It is sent in the X-Display-Token header,
 * without cookies, so the cashier's sign-in session is never used here.
 *
 * Another device (iPad, QR code): the link has a one-time pairing code instead (#p=...). It is removed from the
 * address bar at once and exchanged ONCE with the server for this device's own token (pair.php).
 *
 * Every POLL_MS the window asks for the state "since" the version it shows:
 *   - an answer older than the newest one already handled is ignored (out-of-order answers);
 *   - a version lower than the one shown is ignored;
 *   - no successful answer for STALE_MS: the quotation is hidden and "not connected" is shown;
 *   - "cashier_offline": the cashier page is closed or lost connection, so no prices are shown;
 *   - "invalid": pairing ended (logout, expiry, lost access): the token is forgotten.
 */

const POLL_MS = 1500;
const STALE_MS = 6000;
const REQUEST_TIMEOUT_MS = 5000;
const TOKEN_STORAGE_KEY = "musagh_customer_display_token";

let pairingCode = "";        // One-time code from a QR link (another device), exchanged for a token at start
let displayToken = readDisplayToken();
let shownVersion = 0;          // Version of the state on screen (0 = nothing trustworthy shown)
let requestCounter = 0;        // Numbers each request
let newestAnswered = 0;        // Newest request number that got an answer
let lastSuccessAt = Date.now();
let currentScreen = "connecting";
let thankYouTimer = null;
let lastNames = null;
let lastState = null;

/* ---------- Token ---------- */

function readDisplayToken() {
  let token = "";
  try {
    if (window.location.hash.startsWith("#p=")) {
      pairingCode = /^[0-9a-f]{32}$/.test(window.location.hash.slice(3)) ? window.location.hash.slice(3) : "";
      history.replaceState(null, "", window.location.pathname);   // The code never stays in the address bar
      token = sessionStorage.getItem(TOKEN_STORAGE_KEY) || "";
    } else if (window.location.hash.startsWith("#t=")) {
      token = window.location.hash.slice(3);
      sessionStorage.setItem(TOKEN_STORAGE_KEY, token);
      history.replaceState(null, "", window.location.pathname);   // Remove the token from the address bar
    } else {
      token = sessionStorage.getItem(TOKEN_STORAGE_KEY) || "";
    }
  } catch {
    // Storage blocked: the token still works until this window is refreshed
  }
  return /^[0-9a-f]{64}$/.test(token) ? token : "";
}

/** Another device: exchanges the one-time pairing code for this device's own display token. */
async function pairThisDevice() {
  try {
    const response = await fetch("/api/customer-display/pair.php", {
      method: "POST", headers: { "X-Pairing-Code": pairingCode }, credentials: "omit", cache: "no-store", referrerPolicy: "no-referrer",
    });
    const data = await response.json();
    if (response.ok && /^[0-9a-f]{64}$/.test(data.token)) {
      displayToken = data.token;
      try { sessionStorage.setItem(TOKEN_STORAGE_KEY, displayToken); } catch { /* works until a refresh */ }
    }
  } catch {
    // Network problem: an older token of this window (if any) is still tried; otherwise "pairing ended" is shown
  }
  pairingCode = "";
  lastSuccessAt = Date.now();
}

function forgetDisplayToken() {
  displayToken = "";
  try { sessionStorage.removeItem(TOKEN_STORAGE_KEY); } catch { /* nothing to do */ }
}

/* ---------- Formatting ---------- */

/** 1234567 fils -> "1,234.567" (whole numbers only, so no rounding errors). */
function formatFils(fils) {
  const sign = fils < 0 ? "-" : "";
  const text = String(Math.abs(fils)).padStart(4, "0");
  const whole = text.slice(0, -3).replace(/\B(?=(\d{3})+(?!\d))/g, ",");
  return sign + whole + "." + text.slice(-3);
}

function formatGrams(mg) {
  return formatFils(mg);   // Same 3-decimal format: 4250 mg -> 4.250
}

function setText(id, text) {
  document.getElementById(id).textContent = text;
}

/* ---------- Screens ---------- */

function showScreen(name) {
  currentScreen = name;
  ["connecting", "welcome", "quotation", "thank-you", "offline", "invalid"].forEach(function (screen) {
    document.getElementById("screen-" + screen).hidden = screen !== name;
  });
}

let shopLogoRequested = false;
/** The shop / branch logo (if one is set) replaces the Musagh logo; fetched once with the token in a header. */
async function loadShopLogo() {
  shopLogoRequested = true;
  try {
    const response = await fetch("/api/customer-display/logo.php", {
      headers: { "X-Display-Token": displayToken }, credentials: "omit", cache: "no-store", referrerPolicy: "no-referrer",
    });
    if (!response.ok) return;   // No logo: the Musagh logo stays
    const holder = document.getElementById("cd-shop-logo");
    holder.querySelector("img").src = URL.createObjectURL(await response.blob());
    holder.querySelector("img").alt = lastNames ? tx(lastNames.shop.name_ar, lastNames.shop.name_en) : "";
    holder.hidden = false;
    document.getElementById("cd-musagh-logo").hidden = true;
  } catch {
    // Network problem: the Musagh logo stays
  }
}

function showNames(data) {
  if (!data.shop) return;
  lastNames = data;
  if (!shopLogoRequested && displayToken) loadShopLogo();
  setText("cd-shop-name", tx(data.shop.name_ar, data.shop.name_en));
  setText("cd-branch-name", tx(data.branch.name_ar, data.branch.name_en));
}

/* ---------- Item pictures ---------- */

// Simple line drawings for items without a photo (constant markup, never built from server data)
const TYPE_ICONS = {
  ring: '<circle cx="24" cy="29" r="11"/><circle cx="24" cy="29" r="8"/><path d="M19 15.5 24 9l5 6.5-5 3.5z"/>',
  bracelet: '<ellipse cx="24" cy="24" rx="17" ry="11"/><ellipse cx="24" cy="24" rx="12.5" ry="7"/><path d="M10 19.5c2 1.5 4 2 6 2.2M38 19.5c-2 1.5-4 2-6 2.2"/>',
  necklace: '<path d="M9 7c0 13 6.5 21 15 21S39 20 39 7"/><path d="M24 28v3"/><path d="M24 31l-4.5 5.5L24 42l4.5-5.5z"/>',
  earrings: '<circle cx="15" cy="9" r="2.5"/><path d="M15 11.5V16"/><path d="M15 16c-4.5 5-5 12.5 0 16 5-3.5 4.5-11 0-16z"/><circle cx="33" cy="9" r="2.5"/><path d="M33 11.5V16"/><path d="M33 16c-4.5 5-5 12.5 0 16 5-3.5 4.5-11 0-16z"/>',
  other: '<path d="M11 18l6.5-8h13l6.5 8L24 37z"/><path d="M11 18h26M17.5 10 21 18l3-8 3 8 3.5-8M24 37l-3-19M24 37l3-19"/>',
};

const photoUrls = new Map();   // ref -> object URL ("" while loading, null when there is no photo)

function typeIcon(typeKey) {
  const holder = document.createElement("div");
  holder.className = "cd-type-icon";
  holder.innerHTML = '<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
    + (TYPE_ICONS[typeKey] || TYPE_ICONS.other) + "</svg>";
  return holder;
}

/** The photo is fetched with the token in a header (never in the URL) and shown from memory. */
async function loadPhoto(ref) {
  photoUrls.set(ref, "");
  try {
    const response = await fetch("/api/customer-display/photo.php?ref=" + encodeURIComponent(ref), {
      headers: { "X-Display-Token": displayToken }, credentials: "omit", cache: "no-store", referrerPolicy: "no-referrer",
    });
    if (!response.ok) throw new Error("no photo");
    const url = URL.createObjectURL(await response.blob());
    if (!photoUrls.has(ref)) { URL.revokeObjectURL(url); return; }   // The item left the cart meanwhile
    photoUrls.set(ref, url);
  } catch {
    if (photoUrls.has(ref)) photoUrls.set(ref, null);
  }
  // Show it where this item is on screen now
  document.querySelectorAll('[data-ref="' + ref + '"] .cd-media').forEach(function (media) { fillMedia(media, ref, null); });
}

/** Photo if there is one, otherwise the item type's drawing. */
function fillMedia(media, ref, line) {
  const url = photoUrls.get(ref);
  if (url) {
    const image = document.createElement("img");
    image.src = url;
    image.alt = "";
    image.draggable = false;
    media.replaceChildren(image);
    media.classList.add("has-photo");
  } else if (line) {
    media.replaceChildren(typeIcon(line.type_key));
  }
}

/** Photos of items that left the cart are removed from memory. */
function forgetOldPhotos(lines) {
  const current = new Set(lines.map(function (line) { return line.ref; }));
  photoUrls.forEach(function (url, ref) {
    if (!current.has(ref)) {
      if (url) URL.revokeObjectURL(url);
      photoUrls.delete(ref);
    }
  });
}

/* ---------- Quotation ---------- */

let shownRef = "";             // The item in the main card (it is animated only when another item comes)

function element(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined) node.textContent = text;   // Text only: nothing from the server is run as HTML
  return node;
}

function money(fils) {
  const wrapper = element("span", "cd-money");
  wrapper.append(element("span", "cd-amount", formatFils(fils)), " ", element("span", "cd-unit", tx("د.ب", "BHD")));
  return wrapper;
}

function itemMedia(line, className) {
  const media = element("div", "cd-media " + className);
  fillMedia(media, line.ref, line);
  if (line.has_photo && !photoUrls.has(line.ref)) loadPhoto(line.ref);
  return media;
}

function grams(line) {
  return formatGrams(line.weight_mg) + " " + tx("غ", "g");
}

/** Reference gold price per gram for this item's karat, from the same server pricing as the item's price. */
function gramRate(line) {
  return formatFils(line.karat_rate_fils) + " " + tx("د.ب/غ", "BHD/g");
}

/** The item being looked at: its price, what it is made of, and (if any) its approved or allowed discount. */
function renderItem(line, quotation) {
  const card = document.getElementById("cd-item");
  const media = document.getElementById("cd-item-media");
  media.className = "cd-media cd-item-media" + (line.has_photo ? " is-photo" : " is-icon");
  media.dataset.ref = line.ref;
  card.dataset.ref = line.ref;
  fillMedia(media, line.ref, line);
  if (line.has_photo && !photoUrls.has(line.ref)) loadPhoto(line.ref);
  setText("cd-item-type", tx(line.type_ar, line.type_en));
  setText("cd-item-name", tx(line.description_ar, line.description_en));
  setText("cd-item-code", line.code || "");
  setText("cd-item-karat", line.karat + "K");
  setText("cd-item-weight", grams(line));

  // Price: with a discount the original price is crossed out, then the discount, then the final price
  const discounted = line.discount_fils > 0;
  document.getElementById("cd-was").hidden = !discounted;
  setText("cd-was-price", formatFils(line.list_total_fils) + " " + tx("د.ب", "BHD"));
  setText("cd-saving", tx("خصم ", "Discount ") + formatFils(line.discount_fils) + " " + tx("د.ب", "BHD"));
  setText("cd-price", formatFils(line.total_fils));
  setText("cd-price-note", quotation.tax.enabled ? tx("شامل الضريبة والرسوم", "Including VAT and fees") : tx("شامل الرسوم", "Including fees"));

  setText("cd-item-gold", formatFils(line.gold_fils));
  setText("cd-item-making", formatFils(line.making_fils));
  setText("cd-item-fees", formatFils(line.fees_fils));
  document.getElementById("cd-item-discount-row").hidden = !discounted;
  setText("cd-item-discount", "-" + formatFils(line.discount_fils));
  const vatPercent = (quotation.tax.rate_bp / 100).toString();
  setText("cd-vat-label", quotation.tax.enabled ? tx("ضريبة القيمة المضافة " + vatPercent + "٪", "VAT " + vatPercent + "%") : tx("الضريبة", "VAT"));
  setText("cd-item-vat", formatFils(line.vat_fils));
  const gram = document.getElementById("cd-gram");
  gram.replaceChildren(tx("سعر غرام الذهب عيار " + line.karat + ": ", "Gold price per gram, " + line.karat + "K: "), element("bdi", "", gramRate(line)));

  if (line.ref !== shownRef) restartAnimation(card);
  shownRef = line.ref;
}

/** Items looked at before (newest first): name and their current price, to compare. */
function renderViewed(lines) {
  const list = document.getElementById("cd-viewed-list");
  list.replaceChildren();
  lines.slice().reverse().forEach(function (line) {
    const card = element("article", "cd-mini");
    card.dataset.ref = line.ref;
    const text = element("div", "cd-mini-body");
    text.append(element("p", "cd-mini-name", tx(line.description_ar, line.description_en)));
    const meta = element("p", "cd-mini-meta");
    meta.append(element("bdi", "", line.karat + "K"), " · ", element("bdi", "", grams(line)));
    text.append(meta);
    const price = element("div", "cd-mini-price");
    price.append(money(line.total_fils));
    card.append(itemMedia(line, "cd-mini-media"), text, price);
    list.appendChild(card);
  });
  document.getElementById("cd-viewed").hidden = lines.length === 0;
  document.querySelector(".cd-stage").classList.toggle("has-viewed", lines.length > 0);
}

function restartAnimation(node) {
  node.classList.remove("cd-enter");
  void node.offsetWidth;   // Lets the same element play the animation again
  node.classList.add("cd-enter");
}

/** A large price must never be cut: it gets smaller until it fits its card. */
function fitPrice() {
  const amount = document.getElementById("cd-price");
  const box = amount.parentElement;
  amount.style.fontSize = "";
  let size = parseFloat(getComputedStyle(amount).fontSize);
  while (box.scrollWidth > box.clientWidth + 1 && size > 18) {
    size -= 2;
    amount.style.fontSize = size + "px";
  }
}

function showQuotation(quotation) {
  const lines = quotation.lines;
  forgetOldPhotos(lines);
  // The last item of the cart is the one scanned (or rescanned) last: the one the customer is looking at
  renderItem(lines[lines.length - 1], quotation);
  renderViewed(lines.slice(0, -1));
  const updated = new Date(quotation.priced_at).toLocaleTimeString(getLanguage() === "ar" ? "ar-BH-u-nu-latn" : "en-GB", { hour: "2-digit", minute: "2-digit" });
  const stamp = document.getElementById("cd-updated");
  stamp.replaceChildren(tx("آخر تحديث للسعر ", "Price updated "), element("bdi", "", updated));
  showScreen("quotation");
  fitPrice();
}

function showState(state) {
  lastState = state;
  clearTimeout(thankYouTimer);
  if (state.mode === "quotation") {
    showQuotation(state.quotation);
    return;
  }
  forgetOldPhotos([]);   // Nothing of the finished or cancelled sale is kept
  shownRef = "";
  if (state.mode === "thank_you") {
    showScreen("thank-you");
    // After the thank-you time, the welcome screen: the completed sale is never shown again
    thankYouTimer = setTimeout(function () { showScreen("welcome"); }, state.seconds_left * 1000);
  } else {
    showScreen("welcome");
  }
}

/* ---------- Asking the server ---------- */

async function poll() {
  if (!displayToken) {
    showScreen("invalid");
    return;   // No polling without a token
  }
  const requestNumber = ++requestCounter;
  const controller = new AbortController();
  const timeout = setTimeout(function () { controller.abort(); }, REQUEST_TIMEOUT_MS);
  try {
    const response = await fetch("/api/customer-display/state.php?since=" + shownVersion, {
      headers: { "X-Display-Token": displayToken },
      credentials: "omit",              // Never send the cashier's cookies
      cache: "no-store",
      referrerPolicy: "no-referrer",
      signal: controller.signal,
    });
    const serverVersion = response.headers.get("X-App-Version");
    const pageVersion = (document.querySelector('meta[name="app-version"]') || {}).content;
    if (serverVersion && pageVersion && serverVersion !== pageVersion) {
      window.location.reload();   // The program was updated: this read-only screen loads the new version itself
      return;
    }
    const data = await response.json();
    if (requestNumber < newestAnswered) return;   // An older answer arrived late: ignore it
    newestAnswered = requestNumber;
    lastSuccessAt = Date.now();

    if (data.status === "invalid") {
      forgetDisplayToken();   // poll() stops: the cashier must open the display again
      shownVersion = 0;
      showScreen("invalid");
      return;
    }
    showNames(data);
    if (data.status === "cashier_offline") {
      shownVersion = 0;   // Ask for the full state once the cashier is back
      showScreen("offline");
    } else if (data.status === "ok" && data.version > shownVersion) {
      shownVersion = data.version;
      showState(data.state);
    }
  } catch {
    // Network problem or timeout: checkStale() shows "not connected" if it lasts
  } finally {
    clearTimeout(timeout);
    if (displayToken) setTimeout(poll, POLL_MS);   // Always ask again, unless pairing ended
  }
}

/** No successful answer for a while: never leave an old quotation on screen. */
function checkStale() {
  if (currentScreen === "invalid") return;
  if (Date.now() - lastSuccessAt > STALE_MS && currentScreen !== "offline") {
    shownVersion = 0;
    showScreen("offline");
  }
}

/* ---------- Full screen and language ---------- */

// Safari on iPad uses the webkit names; where full screen is not available (iPhone) the button is hidden
const fullscreenButton = document.getElementById("cd-fullscreen");
const root = document.documentElement;
const enterFullscreen = root.requestFullscreen || root.webkitRequestFullscreen;
fullscreenButton.hidden = !enterFullscreen;
fullscreenButton.addEventListener("click", function () {
  if (document.fullscreenElement || document.webkitFullscreenElement) {
    (document.exitFullscreen || document.webkitExitFullscreen).call(document);
  } else if (enterFullscreen) {
    enterFullscreen.call(root);
  }
});

document.addEventListener("languagechange", function () {
  if (lastNames) showNames(lastNames);
  if (currentScreen === "quotation" && lastState) showQuotation(lastState.quotation);
});

window.addEventListener("resize", function () {
  if (currentScreen === "quotation") fitPrice();
});

(pairingCode ? pairThisDevice() : Promise.resolve()).then(poll);
setInterval(checkStale, 1000);
