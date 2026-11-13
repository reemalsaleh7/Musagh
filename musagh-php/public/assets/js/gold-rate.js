/*
 * Gold rate panel: shows the last real rate saved on the server, then asks /api/gold-rate.php
 * for a newer one. Nothing here ever makes up a price: when no real rate exists the panel says
 * "unavailable", and an old rate is clearly marked as outdated.
 */

const goldRatePanel = document.getElementById("gold-rate-panel");
let goldRateData = null;

function formatBhd(fils) {
  return (fils / 1000).toFixed(3);
}

function formatBahrainTime(isoText) {
  if (!isoText) return "—";
  const locale = getLanguage() === "ar" ? "ar-BH-u-nu-latn" : "en-GB";
  return new Intl.DateTimeFormat(locale, {
    timeZone: "Asia/Bahrain", day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit",
  }).format(new Date(isoText));
}

function renderGoldRateStatus(status) {
  const badge = document.getElementById("gold-rate-status");
  const colours = { fresh: "badge-success", stale: "badge-warning", unavailable: "badge-danger" };
  badge.className = "badge " + colours[status];
  badge.textContent = t("rate." + status);
}

function renderGoldRateGrid(rate) {
  const grid = document.getElementById("gold-rate-grid");
  grid.innerHTML = "";
  ["24", "22", "21", "18"].forEach(function (karat) {
    const tile = document.createElement("div");
    tile.className = "gold-rate-tile";

    const label = document.createElement("div");
    label.className = "gold-rate-karat";
    label.textContent = tx("عيار ", "") + karat + "K";

    const value = document.createElement("div");
    value.className = "gold-rate-value num ltr";
    value.textContent = rate ? formatBhd(rate.fils_per_gram[karat]) : "—";

    const unit = document.createElement("div");
    unit.className = "muted-text small-text";
    unit.textContent = tx("د.ب / غ", "BHD / g");

    tile.append(label, value, unit);
    grid.appendChild(tile);
  });
}

function renderGoldRateMessage(data) {
  let message = "";
  if (data.status === "unavailable") {
    message = tx(
      "سعر الذهب غير متوفر: لم يتم الحصول على أي سعر حقيقي من المزود بعد. لا يمكن حساب الأسعار حتى يتوفر.",
      "Gold price unavailable: no real price has been received from the provider yet. Prices cannot be calculated until one is available."
    );
  } else if (data.status === "stale") {
    message = tx(
      "هذا آخر سعر حقيقي تم جلبه، لكنه أقدم من " + data.max_age_hours + " ساعة. لا يُستخدم للبيع حتى يتحدّث.",
      "This is the last real price received, but it is older than " + data.max_age_hours + " hours. It must not be used for sales until it is refreshed."
    );
  }
  if (data.last_error) {
    message += (message ? " " : "") + tx(
      "تعذّر الاتصال بمزود السعر الآن، فالمعروض هو آخر سعر حقيقي محفوظ.",
      "The price provider could not be reached just now, so the last real saved price is shown."
    );
  }
  document.getElementById("gold-rate-message-text").textContent = message;
  document.getElementById("gold-rate-message").hidden = message === "";
}

function renderGoldRateSource(rate) {
  const source = document.getElementById("gold-rate-source");
  if (!rate) {
    source.textContent = t("rate.source") + ": gold-api.com";
    return;
  }
  const spot = Number(rate.spot_usd_per_ounce).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  source.textContent =
    t("rate.source") + ": " + rate.source + " · " +
    tx("السعر الفوري XAU/USD ", "Spot XAU/USD ") + "$" + spot + tx(" للأونصة", " per oz") + " · " +
    tx("التحويل: 1 دولار = ", "Conversion: 1 USD = ") + Number(rate.usd_to_bhd).toFixed(3) + tx(" د.ب (الربط الرسمي - مصرف البحرين المركزي)", " BHD (official CBB peg)") + " · " +
    tx("حدّثه المزود: ", "Provider update: ") + formatBahrainTime(rate.provider_updated_at) + " · " +
    tx("جُلب: ", "Fetched: ") + formatBahrainTime(rate.fetched_at);
}

function renderGoldRate(data) {
  goldRateData = data;
  renderGoldRateStatus(data.status);
  renderGoldRateGrid(data.rate);
  renderGoldRateMessage(data);
  renderGoldRateSource(data.rate);
  document.dispatchEvent(new CustomEvent("goldratechange", { detail: data }));
}

async function loadGoldRate(forceRefresh) {
  const button = document.getElementById("gold-rate-refresh");
  button.disabled = true;
  const result = forceRefresh ? await postJson("/api/gold-rate.php") : await getJson("/api/gold-rate.php");
  button.disabled = false;
  if (result.ok) {
    renderGoldRate(result.data);
  } else if (forceRefresh) {
    showToast(errorMessage(result.data.error), "error");
  }
}

if (goldRatePanel) {
  renderGoldRate(JSON.parse(goldRatePanel.dataset.initial));
  loadGoldRate(false);
  document.getElementById("gold-rate-refresh").addEventListener("click", function () { loadGoldRate(true); });
  document.addEventListener("languagechange", function () { if (goldRateData) renderGoldRate(goldRateData); });
}
