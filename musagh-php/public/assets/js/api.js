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
