/*
 * Customer display window (read-only).
 *
 * Token: arrives once in the URL fragment (#t=...), is kept in sessionStorage (this window only, so a
 * refresh keeps working) and removed from the address bar. It is sent in the X-Display-Token header,
 * without cookies, so the cashier's sign-in session is never used here.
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
    if (window.location.hash.startsWith("#t=")) {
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

function showNames(data) {
  if (!data.shop) return;
  lastNames = data;
  setText("cd-shop-name", tx(data.shop.name_ar, data.shop.name_en));
  setText("cd-branch-name", tx(data.branch.name_ar, data.branch.name_en));
}

function cell(row, text, className) {
  const td = document.createElement("td");
  td.textContent = text;   // Text only: nothing from the server is run as HTML
  if (className) td.className = className;
  row.appendChild(td);
}

function showQuotation(quotation) {
  const body = document.getElementById("cd-lines");
  body.innerHTML = "";
  quotation.lines.forEach(function (line) {
    const row = document.createElement("tr");
    const item = document.createElement("td");
    const name = document.createElement("div");
    name.className = "cd-item-name";
    name.textContent = tx(line.type_ar, line.type_en);
    const detail = document.createElement("div");
    detail.className = "cd-item-detail";
    detail.textContent = tx(line.description_ar, line.description_en);
    item.append(name, detail);
    row.appendChild(item);
    cell(row, line.karat + "K", "num");
    cell(row, formatGrams(line.weight_mg), "num");
    cell(row, formatFils(line.karat_rate_fils), "num");
    cell(row, formatFils(line.gold_fils), "num");
    cell(row, formatFils(line.making_fils), "num");
    cell(row, formatFils(line.fees_fils), "num");
    cell(row, line.discount_fils > 0 ? "-" + formatFils(line.discount_fils) : "—", "num");
    cell(row, formatFils(line.vat_fils), "num");
    cell(row, formatFils(line.total_fils), "num cd-line-total");
    body.appendChild(row);
  });

  const totals = quotation.totals;
  setText("cd-total-gold", formatFils(totals.gold_fils));
  setText("cd-total-making", formatFils(totals.making_fils));
  setText("cd-total-fees", formatFils(totals.fees_fils));
  document.getElementById("cd-discount-row").hidden = totals.discount_fils === 0;
  setText("cd-total-discount", "-" + formatFils(totals.discount_fils));
  const vatPercent = (quotation.tax.rate_bp / 100).toString();
  setText("cd-vat-label", quotation.tax.enabled ? tx("ضريبة القيمة المضافة (" + vatPercent + "٪)", "VAT (" + vatPercent + "%)") : tx("الضريبة", "VAT"));
  setText("cd-total-vat", formatFils(totals.vat_fils));
  setText("cd-total", formatFils(totals.total_fils));
  const updated = new Date(quotation.rate.updated_at).toLocaleString(getLanguage() === "ar" ? "ar-BH-u-nu-latn" : "en-GB", { dateStyle: "short", timeStyle: "short" });
  setText("cd-rate-note", tx("سعر الذهب المرجعي من ", "Reference gold price from ") + quotation.rate.source + " · " + updated);
  showScreen("quotation");
}

function showState(state) {
  lastState = state;
  clearTimeout(thankYouTimer);
  if (state.mode === "quotation") {
    showQuotation(state.quotation);
  } else if (state.mode === "thank_you") {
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

document.getElementById("cd-fullscreen").addEventListener("click", function () {
  if (document.fullscreenElement) {
    document.exitFullscreen();
  } else if (document.documentElement.requestFullscreen) {
    document.documentElement.requestFullscreen();
  }
});

document.addEventListener("languagechange", function () {
  if (lastNames) showNames(lastNames);
  if (currentScreen === "quotation" && lastState) showQuotation(lastState.quotation);
});

poll();
setInterval(checkStale, 1000);
