/*
 * Gold rate panel: shows the last real rate saved on the server, then asks /api/gold-rate.php
 * for a newer one. Nothing here ever makes up a price: when no real rate exists the panel says
 * "unavailable", and an old rate is clearly marked as outdated.
 *
 * The browser only ever talks to /api/gold-rate.php (Musagh's own server). The gold price provider
 * and its API key are used on the server only.
 *
 * On the Gold Prices page (data-auto-check-seconds="60") the panel checks again every 60 seconds.
 * The server answers from its database and calls the provider only when the price is due.
 */

const goldRatePanel = document.getElementById("gold-rate-panel");
const DEFAULT_DISPLAY_KARATS = ["24", "22", "21", "18", "14"];
let goldRateData = null;
let goldRateLoading = false;

function formatBhd(fils) {
  return (fils / 1000).toFixed(3).replace(/\B(?=(\d{3})+(?!\d))/g, ",");
}

function formatBahrainTime(isoText) {
  if (!isoText) return "—";
  const locale = getLanguage() === "ar" ? "ar-BH-u-nu-latn" : "en-GB";
  return new Intl.DateTimeFormat(locale, {
    timeZone: "Asia/Bahrain", day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit",
  }).format(new Date(isoText));
}

function renderGoldRateStatus(data) {
  const badge = document.getElementById("gold-rate-status");
  if (data.status === "fresh" && !data.is_current) {
    badge.className = "badge badge-warning";
    badge.textContent = t("rate.notCurrent");
    return;
  }
  const colours = { fresh: "badge-success", stale: "badge-warning", unavailable: "badge-danger" };
  badge.className = "badge " + colours[data.status];
  badge.textContent = t("rate." + data.status);
}

function renderGoldRateGrid(data) {
  const rate = data.rate;
  const karats = (data.karats || DEFAULT_DISPLAY_KARATS).map(String);
  const grid = document.getElementById("gold-rate-grid");
  grid.innerHTML = "";
  karats.forEach(function (karat) {
    const tile = document.createElement("div");
    tile.className = "gold-rate-tile";

    const label = document.createElement("div");
    label.className = "gold-rate-karat";
    label.textContent = tx("عيار ", "") + karat + "K";

    let fils = null;
    let derived = false;
    if (rate) {
      if (rate.display_fils_per_gram && rate.display_fils_per_gram[karat] !== undefined) {
        fils = rate.display_fils_per_gram[karat];
        derived = Boolean(rate.display_derived && rate.display_derived[karat]);
      } else if (rate.fils_per_gram[karat] !== undefined) {
        fils = rate.fils_per_gram[karat];
        derived = karat !== "24";
      }
    }

    const value = document.createElement("div");
    value.className = "gold-rate-value num ltr";
    value.textContent = fils === null ? "—" : formatBhd(fils);

    const unit = document.createElement("div");
    unit.className = "muted-text small-text gold-rate-unit";
    unit.textContent = tx("د.ب / غ", "BHD / g");

    tile.append(label, value, unit);
    if (fils !== null && derived) {
      const note = document.createElement("div");
      note.className = "muted-text small-text";
      note.textContent = t("rate.derived");
      tile.appendChild(note);
    }
    grid.appendChild(tile);
  });
}

function renderGoldRateUpdated(rate) {
  const line = document.getElementById("gold-rate-updated");
  if (!line) return;
  line.textContent = t("rate.updated") + ": " + (rate ? formatBahrainTime(rate.fetched_at) : "—") +
    tx(" (بتوقيت البحرين)", " (Bahrain time)");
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
      "تعذّر الاتصال بمزود السعر، فالمعروض هو آخر سعر حقيقي محفوظ وقد لا يكون محدّثًا.",
      "The price provider is not available right now, so the last real saved price is shown. It may not be current."
    );
  } else if (data.status === "fresh" && !data.is_current) {
    message += (message ? " " : "") + tx(
      "لم يتحدّث السعر في موعده (كل " + data.refresh_minutes + " دقائق)، فقد لا يكون محدّثًا.",
      "The price was not refreshed on schedule (every " + data.refresh_minutes + " minutes), so it may not be current."
    );
  }
  document.getElementById("gold-rate-message-text").textContent = message;
  document.getElementById("gold-rate-message").hidden = message === "";
}

function renderGoldRateSource(rate) {
  const source = document.getElementById("gold-rate-source");
  source.textContent = "";
  if (!rate) {
    source.textContent = t("rate.source") + ": —";
    return;
  }
  const spot = Number(rate.spot_usd_per_ounce).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const conversion = rate.source === "goldapi.dev"
    ? tx("تحويل المزود: 1 دولار = ", "Provider conversion: 1 USD = ") + Number(rate.usd_to_bhd).toFixed(4) +
      tx(" د.ب (مُتحقق منه مقابل الربط الرسمي 0.376)", " BHD (checked against the official 0.376 peg)")
    : tx("التحويل: 1 دولار = ", "Conversion: 1 USD = ") + Number(rate.usd_to_bhd).toFixed(3) +
      tx(" د.ب (الربط الرسمي - مصرف البحرين المركزي)", " BHD (official CBB peg)");

  source.append(t("rate.source") + ": ");
  if (rate.attribution_url) {
    // Required by the goldapi.dev free plan: a visible link near the prices.
    const link = document.createElement("a");
    link.href = rate.attribution_url;
    link.target = "_blank";
    link.rel = "noopener noreferrer";
    link.textContent = rate.source;
    source.appendChild(link);
  } else {
    source.append(rate.source);
  }
  source.append(
    " · " + tx("السعر الفوري XAU/USD ", "Spot XAU/USD ") + "$" + spot + tx(" للأونصة", " per oz") +
    " · " + conversion +
    " · " + tx("حدّثه المزود: ", "Provider update: ") + formatBahrainTime(rate.provider_updated_at) +
    " · " + tx("جُلب: ", "Fetched: ") + formatBahrainTime(rate.fetched_at)
  );
}

function renderGoldRate(data) {
  goldRateData = data;
  renderGoldRateStatus(data);
  renderGoldRateGrid(data);
  renderGoldRateUpdated(data.rate);
  renderGoldRateMessage(data);
  renderGoldRateSource(data.rate);
  document.dispatchEvent(new CustomEvent("goldratechange", { detail: data }));
}

async function loadGoldRate(forceRefresh) {
  if (goldRateLoading) return;
  goldRateLoading = true;
  const button = document.getElementById("gold-rate-refresh");
  button.disabled = true;
  const result = forceRefresh ? await postJson("/api/gold-rate.php") : await getJson("/api/gold-rate.php");
  button.disabled = false;
  goldRateLoading = false;
  if (result.ok) {
    renderGoldRate(result.data);
  } else if (forceRefresh) {
    showToast(errorMessage(result.data.error), "error");
  } else if (goldRateData && result.status === 0) {
    // Musagh's own server could not be reached: keep the last prices, clearly marked.
    renderGoldRate(Object.assign({}, goldRateData, { is_current: false, last_error: "PROVIDER_UNAVAILABLE" }));
  }
}

if (goldRatePanel) {
  renderGoldRate(JSON.parse(goldRatePanel.dataset.initial));
  loadGoldRate(false);
  document.getElementById("gold-rate-refresh").addEventListener("click", function () { loadGoldRate(true); });
  document.addEventListener("languagechange", function () { if (goldRateData) renderGoldRate(goldRateData); });

  const autoCheckSeconds = Number(goldRatePanel.dataset.autoCheckSeconds || 0);
  if (autoCheckSeconds > 0) {
    setInterval(function () {
      if (!document.hidden) loadGoldRate(false);
    }, autoCheckSeconds * 1000);
    // Check straight away when the user comes back to the tab
    document.addEventListener("visibilitychange", function () { if (!document.hidden) loadGoldRate(false); });
  }
}
