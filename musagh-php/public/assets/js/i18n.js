/*
 * Arabic / English support.
 *
 * - Arabic is the default language and uses right-to-left layout.
 * - The chosen language is remembered in localStorage (a viewer preference only).
 * - In HTML, mark translatable text like this:
 *     <span data-i18n="common.email"></span>               -> uses TRANSLATIONS
 *     <span data-ar="مرحبا" data-en="Hello"></span>        -> inline text for one page
 *     <input data-ar-placeholder="بحث" data-en-placeholder="Search">
 */

const LANGUAGE_STORAGE_KEY = "musagh.lang";

function getLanguage() {
  try {
    return localStorage.getItem(LANGUAGE_STORAGE_KEY) === "en" ? "en" : "ar";
  } catch {
    return "ar";
  }
}

function setLanguage(language) {
  try {
    localStorage.setItem(LANGUAGE_STORAGE_KEY, language);
  } catch {
    // Storage blocked (private mode): the language still changes for this page.
  }
  applyLanguage(language);
}

function toggleLanguage() {
  setLanguage(getLanguage() === "ar" ? "en" : "ar");
}

/** Translates a dictionary key, replacing {placeholders} with values. */
function t(key, values) {
  const entry = TRANSLATIONS[key];
  let text = entry ? entry[getLanguage() === "ar" ? 0 : 1] : key;
  if (values) {
    for (const name in values) {
      text = text.replaceAll("{" + name + "}", String(values[name]));
    }
  }
  return text;
}

/** Picks the Arabic or English text. */
function tx(arabicText, englishText) {
  return getLanguage() === "ar" ? arabicText : englishText;
}

/** Updates the <html> tag and every translatable element on the page. */
function applyLanguage(language) {
  const html = document.documentElement;
  html.lang = language;
  html.dir = language === "ar" ? "rtl" : "ltr";

  document.querySelectorAll("[data-i18n]").forEach(function (element) {
    element.textContent = t(element.dataset.i18n);
  });

  document.querySelectorAll("[data-ar]").forEach(function (element) {
    element.textContent = language === "ar" ? element.dataset.ar : element.dataset.en;
  });

  document.querySelectorAll("[data-ar-placeholder]").forEach(function (element) {
    element.placeholder = language === "ar" ? element.dataset.arPlaceholder : element.dataset.enPlaceholder;
  });

  document.dispatchEvent(new CustomEvent("languagechange", { detail: { language: language } }));
}

// Apply the saved language as soon as the page loads.
document.addEventListener("DOMContentLoaded", function () {
  applyLanguage(getLanguage());

  document.querySelectorAll("[data-action='toggle-language']").forEach(function (button) {
    button.addEventListener("click", toggleLanguage);
  });
});
