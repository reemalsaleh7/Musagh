/*
 * Small helper for calling the PHP API.
 * Sends the CSRF token on every request and returns { ok, status, data }.
 */

function getCsrfToken() {
  const meta = document.querySelector('meta[name="csrf-token"]');
  return meta ? meta.content : "";
}

function setCsrfToken(token) {
  const meta = document.querySelector('meta[name="csrf-token"]');
  if (meta) meta.content = token;
}

/*
 * Program updated while this page was open: the page still runs its old code and texts, which no longer match the
 * server (e.g. an old discount format is refused and shown as a generic error). Every API answer carries the
 * server's version (X-App-Version); when it differs from this page's <meta name="app-version">, a bar asks the
 * user to reload. pageIsOutdated() lets pages stop actions (e.g. checkout) until then.
 */
let appOutdated = false;
function pageIsOutdated() {
  return appOutdated;
}
function checkAppVersion(response) {
  const meta = document.querySelector('meta[name="app-version"]');
  const server = response && response.headers ? response.headers.get("X-App-Version") : null;
  if (!meta || !server || server === meta.content || appOutdated) return;
  appOutdated = true;
  const bar = document.createElement("div");
  bar.className = "app-update-bar";
  bar.setAttribute("role", "alert");
  const text = document.createElement("span");
  text.textContent = tx("تم تحديث البرنامج بعد فتح هذه الصفحة. أعد تحميل الصفحة قبل المتابعة حتى تعمل الأسعار والخصومات بشكل صحيح.",
    "The program was updated after this page was opened. Reload the page before continuing so prices and discounts work correctly.");
  const button = document.createElement("button");
  button.type = "button";
  button.className = "button button-primary button-small";
  button.textContent = tx("إعادة تحميل الصفحة", "Reload page");
  button.addEventListener("click", function () { window.location.reload(); });
  bar.append(text, button);
  document.body.prepend(bar);
}

async function callApi(url, method, body) {
  const options = {
    method: method,
    credentials: "same-origin",
    headers: { "X-CSRF-Token": getCsrfToken() },
  };
  if (body !== undefined) {
    options.headers["Content-Type"] = "application/json";
    options.body = JSON.stringify(body);
  }

  try {
    const response = await fetch(url, options);
    checkAppVersion(response);
    const data = await response.json().catch(function () { return {}; });
    return { ok: response.ok, status: response.status, data: data };
  } catch {
    return { ok: false, status: 0, data: { error: "NETWORK" } };
  }
}

function postJson(url, body) {
  return callApi(url, "POST", body || {});
}

function getJson(url) {
  return callApi(url, "GET");
}

/** Uploads a FormData (files) with the CSRF token. The browser sets the multipart content type. */
async function postFormData(url, formData) {
  try {
    const response = await fetch(url, {
      method: "POST",
      credentials: "same-origin",
      headers: { "X-CSRF-Token": getCsrfToken() },
      body: formData,
    });
    checkAppVersion(response);
    const data = await response.json().catch(function () { return {}; });
    return { ok: response.ok, status: response.status, data: data };
  } catch {
    return { ok: false, status: 0, data: { error: "NETWORK" } };
  }
}

/** Turns an API error code into a translated message. */
function errorMessage(code) {
  const key = "err." + code;
  return TRANSLATIONS[key] ? t(key) : t("err.generic");
}

// Any element with data-action="sign-out" signs out and returns to the login page.
document.addEventListener("DOMContentLoaded", function () {
  document.querySelectorAll("[data-action='sign-out']").forEach(function (button) {
    button.addEventListener("click", async function () {
      await postJson("/api/logout.php");
      window.location.href = "/index.php";
    });
  });
});
