/*
 * Arabic / English support in the browser.
 *
 * - Arabic is the default language and uses right-to-left layout.
 * - The choice is saved in the "musagh_lang" cookie so PHP renders the next page in the
 *   same language (no flash of the wrong language).
 * - TRANSLATIONS (from assets/lang/translations.json) is printed into each page by PHP.
 * - Translatable elements:
 *     <span data-i18n="common.email"></span>               -> dictionary key
 *     <span data-ar="مرحبا" data-en="Hello"></span>        -> inline text
 *     <input data-ar-placeholder="بحث" data-en-placeholder="Search">
 *     <button data-ar-title="..." data-en-title="...">     -> tooltip / aria-label
 */

const LANGUAGE_COOKIE = "musagh_lang";

function getLanguage() {
  return document.cookie.split("; ").includes(LANGUAGE_COOKIE + "=ar") ? "ar" : "en";
}

function setLanguage(language) {
  document.cookie = LANGUAGE_COOKIE + "=" + language + "; path=/; max-age=31536000; SameSite=Lax";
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
  const isArabic = language === "ar";

  document.querySelectorAll("[data-i18n]").forEach(function (element) {
    element.textContent = t(element.dataset.i18n);
  });
  document.querySelectorAll("[data-ar]").forEach(function (element) {
    element.textContent = isArabic ? element.dataset.ar : element.dataset.en;
  });
  document.querySelectorAll("[data-ar-placeholder]").forEach(function (element) {
    element.placeholder = isArabic ? element.dataset.arPlaceholder : element.dataset.enPlaceholder;
  });
  document.querySelectorAll("[data-ar-title]").forEach(function (element) {
    const title = isArabic ? element.dataset.arTitle : element.dataset.enTitle;
    element.title = title;
    element.setAttribute("aria-label", title);
  });
  document.querySelectorAll("option[data-ar]").forEach(function (option) {
    option.textContent = isArabic ? option.dataset.ar : option.dataset.en;
  });

  document.dispatchEvent(new CustomEvent("languagechange", { detail: { language: language } }));
}

document.addEventListener("DOMContentLoaded", function () {
  applyLanguage(getLanguage());

  document.querySelectorAll("[data-action='toggle-language']").forEach(function (button) {
    button.addEventListener("click", toggleLanguage);
  });
});
