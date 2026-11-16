/*
 * Cashier side of the customer display, ONE independent context per cashier tab.
 * Reusable by the sales page (needs api.js for getCsrfToken).
 *
 *   CustomerDisplay.open()                    opens this tab's display window (call it from a button click)
 *   CustomerDisplay.publish(codes, discount)  prices this tab's cart ON THE SERVER and shows it on this tab's display;
 *                                             resolves with the same quotation the customer sees
 *   CustomerDisplay.cancel()                  sale cancelled: this tab's display shows the welcome screen
 *   CustomerDisplay.close()                   ends this tab's display (other tabs keep theirs)
 *   CustomerDisplay.post(url, body)           any other request bound to this tab (e.g. the real "complete sale")
 *   CustomerDisplay.nextSeq()                 update number to send with "complete sale"
 *   CustomerDisplay.listen(fn)                fn(status) with "open", "closed", "moved" or "duplicate";
 *                                             called at once with the latest status if one is already known
 *
 * HOW TABS STAY SEPARATE
 *   The server gives each tab its own context key and nonce when the display is opened. They are kept in this
 *   tab's sessionStorage (so a refresh keeps the display) and sent with every request in the
 *   X-Cashier-Context / X-Cashier-Nonce headers. Other tabs have other contexts, so they can never change
 *   this tab's display.
 *
 * DUPLICATED TABS
 *   "Duplicate tab" copies sessionStorage. When this page loads with a context, it first asks the other tabs
 *   (BroadcastChannel) whether one of them is using that context. If so, this is a duplicate: it drops the
 *   copied context and starts with no display ("duplicate"). Otherwise it "claims" the context: the server
 *   rotates the nonce, and any other tab still using the old one gets CONTEXT_MOVED and stops ("moved").
 */

const CustomerDisplay = (function () {
  const STORAGE_KEY = "musagh_cashier_display_context";
  const CHANNEL_NAME = "musagh-cashier-display-contexts";
  const HEARTBEAT_MS = 10000;
  const DUPLICATE_CHECK_MS = 300;
  const api = {};
  let statusListener = null;
  let lastStatus = null;   // Replayed to a listener registered later (the page script may load after the check)
  const tabId = randomHex(16);                  // This page load only (never sent to the server)
  const channel = "BroadcastChannel" in window ? new BroadcastChannel(CHANNEL_NAME) : null;
  let current = null;                           // { context, nonce, windowName } of THIS tab
  let lastSeq = 0;
  let newestSent = 0;
  let heartbeatTimer = null;

  function randomHex(bytes) {
    const values = new Uint8Array(bytes);
    crypto.getRandomValues(values);
    return Array.from(values, function (b) { return b.toString(16).padStart(2, "0"); }).join("");
  }

  /* ---------- This tab's context (sessionStorage = this tab only, kept on refresh) ---------- */

  function loadStored() {
    try {
      const value = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || "null");
      return value && /^[0-9a-f]{64}$/.test(value.context) && /^[0-9a-f]{64}$/.test(value.nonce) ? value : null;
    } catch {
      return null;
    }
  }

  function remember(value) {
    current = value;
    try { sessionStorage.setItem(STORAGE_KEY, JSON.stringify(value)); } catch { /* still works until refresh */ }
  }

  function forget() {
    current = null;
    try { sessionStorage.removeItem(STORAGE_KEY); } catch { /* nothing to do */ }
  }

  function setStatus(status) {
    if (status !== "open") {
      clearInterval(heartbeatTimer);
      heartbeatTimer = null;
    }
    lastStatus = status;
    if (statusListener) statusListener(status);
  }

  /* ---------- Duplicate-tab detection ---------- */

  // Answer other tabs that ask whether this tab uses a given context
  if (channel) {
    channel.addEventListener("message", function (event) {
      const message = event.data || {};
      if (message.type === "who-has" && message.from !== tabId && current && message.context === current.context) {
        channel.postMessage({ type: "i-have", context: message.context, to: message.from });
      }
    });
  }

  /** True when another open tab already uses this context (this tab is a duplicate). */
  function anotherTabUses(context) {
    if (!channel) return Promise.resolve(false);
    return new Promise(function (resolve) {
      function onMessage(event) {
        const message = event.data || {};
        if (message.type === "i-have" && message.to === tabId && message.context === context) {
          channel.removeEventListener("message", onMessage);
          resolve(true);
        }
      }
      channel.addEventListener("message", onMessage);
      channel.postMessage({ type: "who-has", context: context, from: tabId });
      setTimeout(function () {
        channel.removeEventListener("message", onMessage);
        resolve(false);
      }, DUPLICATE_CHECK_MS);
    });
  }

  /* ---------- Requests bound to this tab ---------- */

  /** POST with the CSRF token and THIS tab's context headers. Returns { ok, status, data } like postJson. */
  async function postForTab(url, body, context) {
    const headers = { "Content-Type": "application/json", "X-CSRF-Token": getCsrfToken() };
    const tab = context === undefined ? current : context;
    if (tab) {
      headers["X-Cashier-Context"] = tab.context;
      headers["X-Cashier-Nonce"] = tab.nonce;
    }
    let result;
    try {
      const response = await fetch(url, { method: "POST", credentials: "same-origin", headers: headers, body: JSON.stringify(body || {}) });
      const data = await response.json().catch(function () { return {}; });
      result = { ok: response.ok, status: response.status, data: data };
    } catch {
      return { ok: false, status: 0, data: { error: "NETWORK" } };
    }
    if (result.data.error === "CONTEXT_MOVED") {
      forget();                 // Another tab now owns this context: this tab stops using it
      setStatus("moved");
    } else if (result.data.error === "DISPLAY_NOT_OPEN" && tab) {
      forget();
      setStatus("closed");
    }
    return result;
  }

  function startHeartbeat() {
    clearInterval(heartbeatTimer);
    heartbeatTimer = setInterval(function () {
      if (current) postForTab("/api/customer-display/heartbeat.php", {});
    }, HEARTBEAT_MS);
  }

  /** On page load: keep this tab's display after a refresh, but never share it with a duplicated tab. */
  const ready = (async function () {
    const stored = loadStored();
    if (!stored) return;
    if (await anotherTabUses(stored.context)) {
      forget();
      setStatus("duplicate");
      return;
    }
    const result = await postForTab("/api/customer-display/claim.php", {}, stored);
    if (result.ok) {
      remember({ context: stored.context, nonce: result.data.nonce, windowName: stored.windowName });
      startHeartbeat();
      setStatus("open");
    } else {
      forget();
    }
  })();

  /** Increasing number that also keeps growing after a page reload (based on the clock). */
  function nextSeq() {
    lastSeq = Math.max(Date.now() * 1000, lastSeq + 1);
    return lastSeq;
  }

  /* ---------- Public functions ---------- */

  /**
   * Must be called directly from a click: the window is opened first (so pop-up blockers allow it), then the
   * server pairs it with THIS tab and the window is sent to the display page with its token in the fragment.
   */
  api.open = async function () {
    const windowName = (current && current.windowName) || "musagh-customer-display-" + tabId;
    const win = window.open("", windowName, "popup,width=1200,height=800");
    if (!win) return { ok: false, data: { error: "POPUP_BLOCKED" } };
    await ready;

    let result = await postForTab("/api/customer-display/open.php", {});
    if (result.data.error === "CONTEXT_IN_USE") {
      forget();   // The stored context belongs to another tab: get a new one for this tab
      result = await postForTab("/api/customer-display/open.php", {}, null);
    }
    if (!result.ok) {
      win.close();
      return result;
    }
    remember({ context: result.data.context, nonce: result.data.nonce, windowName: windowName });
    win.opener = null;   // The display window cannot reach back into the cashier window
    win.location.replace("/customer-display.php#t=" + result.data.token);
    startHeartbeat();
    setStatus("open");
    return { ok: true, data: {} };
  };

  /** Sends this tab's whole cart (all item codes and the discount). Older answers are ignored. */
  api.publish = async function (itemCodes, discountBhd) {
    await ready;
    if (!current) return { ok: false, data: { error: "DISPLAY_NOT_OPEN" } };
    const seq = nextSeq();
    newestSent = seq;
    const result = await postForTab("/api/customer-display/publish.php", { seq: seq, item_codes: itemCodes, discount_bhd: discountBhd || "" });
    if (seq !== newestSent || result.data.error === "STALE_UPDATE") {
      return { ok: false, stale: true, data: {} };   // A newer update was sent meanwhile
    }
    return result;
  };

  api.cancel = async function () {
    await ready;
    if (!current) return { ok: false, data: { error: "DISPLAY_NOT_OPEN" } };
    const seq = nextSeq();
    newestSent = seq;
    return postForTab("/api/customer-display/cancel.php", { seq: seq });
  };

  api.close = async function () {
    await ready;
    if (!current) return { ok: true, data: {} };
    const result = await postForTab("/api/customer-display/close.php", {});
    forget();
    setStatus("closed");
    return result;
  };

  /** Any request bound to this tab's display (e.g. the real checkout, which must send display_seq). */
  api.post = async function (url, body) {
    await ready;
    return postForTab(url, body);
  };

  api.nextSeq = function () {
    const seq = nextSeq();
    newestSent = seq;
    return seq;
  };

  api.listen = function (listener) {
    statusListener = listener;
    if (lastStatus) listener(lastStatus);
  };

  api.isOpen = function () {
    return current !== null;
  };

  return api;
})();
