/*
 * Barcode scanner on EVERY page of an account that can sell (not on the customer display).
 * Loaded in <head>, so it already listens while the rest of the page is still loading.
 *
 * HOW A SCAN IS TOLD APART FROM TYPING
 *   A USB / Bluetooth scanner "types" the whole code very fast (a few milliseconds per character) and usually
 *   ends with Enter or Tab. A run of at least MIN_LENGTH characters, each within MAX_GAP_MS of the previous one, is
 *   a scan. It is handled at once when Enter / Tab arrives; a scanner without an end key is handled IDLE_END_MS
 *   after its last character. Normal typing (slower) is never touched, so search and manual entry keep working.
 *
 * ARABIC OR ENGLISH KEYBOARD
 *   English (Latin) keyboard: the characters are used as they arrive. Arabic keyboard: the same physical keys type
 *   Arabic letters, so the code is read from the PHYSICAL keys (event.code) with the US layout the scanner sends.
 *
 * WHAT HAPPENS
 *   - The scanner's characters are taken back out of any field they reached, and its Enter / Tab is stopped,
 *     so it never submits a form, clicks a button (e.g. "record sale") or moves the focus.
 *   - The code joins this tab's scan queue (sessionStorage), so no scan is lost while a page changes.
 *   - On the sales page the queue is processed at once (one item at a time, in order).
 *   - On any other page: the same tab opens the sales page, which processes the queue there.
 *
 * Settings can be adjusted per computer (e.g. a slow Bluetooth scanner) without changing the code:
 *   localStorage["musagh.scanner.settings"] = '{"maxGapMs": 60, "idleEndMs": 120, "openDelayMs": 400}'
 */

const MusaghScanner = (function () {
  const DEFAULTS = {
    minLength: 4,        // Shortest code accepted as a scan
    maxGapMs: 35,        // Longest pause between two characters of one scan
    idleEndMs: 80,       // Scanner without Enter / Tab: the scan ends after this pause
    suffixGapMs: 150,    // Enter / Tab of the scanner may come this long after the last character
    queueMaxAgeMs: 120000,
    openDelayMs: 0,      // Other pages: wait this long after the LAST scan before opening sales (0 = at once).
                         // Keys pressed during the page change itself (about 0.1-0.2 s) cannot reach any page,
                         // so a shop scanning many items very fast on other pages can set e.g. 400.
  };
  const SETTINGS = Object.assign({}, DEFAULTS, readSettings());
  const QUEUE_KEY = "musagh.scanner.queue";
  const SALES_PATH = "/sales.php";

  // US layout of the physical keys a scanner uses (event.code -> [normal, with Shift])
  const SYMBOLS = {
    Minus: ["-", "_"], Equal: ["=", "+"], Period: [".", ">"], Comma: [",", "<"], Slash: ["/", "?"], Backslash: ["\\", "|"],
    Semicolon: [";", ":"], Quote: ["'", "\""], BracketLeft: ["[", "{"], BracketRight: ["]", "}"], Backquote: ["`", "~"],
    Space: [" ", " "], NumpadSubtract: ["-", "-"], NumpadAdd: ["+", "+"], NumpadDecimal: [".", "."], NumpadDivide: ["/", "/"],
    NumpadMultiply: ["*", "*"],
  };
  const SHIFTED_DIGITS = ")!@#$%^&*(";

  let burst = [];            // Characters of the current fast run
  let lastAt = 0;
  let fields = new Map();    // Fields the run typed into -> their value before the run
  let idleTimer = null;
  let swallowEndUntil = 0;   // A late Enter / Tab of a scan already handled is stopped too
  let handler = null;        // The sales page's function that processes the queue
  let opening = false;
  let openTimer = null;

  function readSettings() {
    try {
      const value = JSON.parse(localStorage.getItem("musagh.scanner.settings") || "{}");
      const clean = {};
      Object.keys(DEFAULTS).forEach(function (name) {
        if (Number.isFinite(value[name]) && value[name] > 0) clean[name] = value[name];
      });
      return clean;
    } catch {
      return {};
    }
  }

  function characterOf(event) {
    // English (or any Latin) keyboard: the character is already the one the scanner meant, case included
    if (event.key && event.key.length === 1 && event.key.charCodeAt(0) >= 0x20 && event.key.charCodeAt(0) < 0x7f) return event.key;
    // Arabic keyboard: the physical key tells which character the scanner meant
    const code = event.code || "";
    if (/^Key[A-Z]$/.test(code)) {
      const caps = event.getModifierState && event.getModifierState("CapsLock");
      return event.shiftKey !== Boolean(caps) ? code.slice(3) : code.slice(3).toLowerCase();
    }
    if (/^Digit[0-9]$/.test(code)) return event.shiftKey ? SHIFTED_DIGITS[Number(code.slice(5))] : code.slice(5);
    if (/^Numpad[0-9]$/.test(code)) return code.slice(6);
    if (SYMBOLS[code]) return SYMBOLS[code][event.shiftKey ? 1 : 0];
    // Unknown physical key (some virtual keyboards): use the character itself
    return event.key && event.key.length === 1 ? event.key : null;
  }

  function isTextField(element) {
    if (!element) return false;
    if (element.isContentEditable) return false;   // Not used in this app; never rewritten
    if (element.tagName === "TEXTAREA") return true;
    return element.tagName === "INPUT" && /^(text|search|email|number|tel|url|password)$/i.test(element.type || "text");
  }

  function rememberField(element) {
    if (!isTextField(element) || fields.has(element)) return;
    let start = null;
    let end = null;
    try { start = element.selectionStart; end = element.selectionEnd; } catch { /* number fields */ }
    fields.set(element, { value: element.value, start: start, end: end });
  }

  /** Takes the scanner's characters back out of the fields they reached. */
  function restoreFields() {
    fields.forEach(function (before, element) {
      if (element.value === before.value) return;
      element.value = before.value;
      try { if (before.start !== null) element.setSelectionRange(before.start, before.end); } catch { /* not selectable */ }
      element.dispatchEvent(new Event("input", { bubbles: true }));
    });
  }

  function reset() {
    burst = [];
    fields = new Map();
    clearTimeout(idleTimer);
    idleTimer = null;
  }

  function stop(event) {
    event.preventDefault();
    event.stopImmediatePropagation();
  }

  function finish() {
    const code = burst.join("").trim();
    restoreFields();
    reset();
    if (code.length >= SETTINGS.minLength) add(code);
  }

  /* ---------- This tab's queue (survives the change to the sales page) ---------- */

  function readQueue() {
    try {
      const queue = JSON.parse(sessionStorage.getItem(QUEUE_KEY) || "[]");
      const oldest = Date.now() - SETTINGS.queueMaxAgeMs;
      return Array.isArray(queue) ? queue.filter(function (entry) { return entry && entry.at >= oldest; }) : [];
    } catch {
      return [];
    }
  }

  function writeQueue(queue) {
    try { sessionStorage.setItem(QUEUE_KEY, JSON.stringify(queue)); } catch { /* storage blocked */ }
  }

  /** Adds a code (from the scanner or typed in the sales page) to this tab's queue and gets it processed. */
  function add(code) {
    const queue = readQueue();
    queue.push({ id: Date.now().toString(36) + Math.random().toString(36).slice(2, 8), code: code, at: Date.now() });
    writeQueue(queue);
    if (window.location.pathname === SALES_PATH) {
      if (handler) handler();   // Otherwise the sales page processes it as soon as its script is ready
      return;
    }
    if (!opening) {
      opening = true;
      if (typeof showToast === "function") showToast(tx("تمت قراءة القطعة، جارٍ فتح المبيعات…", "Item scanned, opening sales…"), "success");
    }
    clearTimeout(openTimer);
    if (SETTINGS.openDelayMs > 0) {
      openTimer = setTimeout(function () { window.location.assign(SALES_PATH); }, SETTINGS.openDelayMs);
    } else {
      window.location.assign(SALES_PATH);
    }
  }

  /* ---------- Listening (capture phase: before any page script) ---------- */

  window.addEventListener("keydown", function (event) {
    if (event.isComposing || event.ctrlKey || event.altKey || event.metaKey) {
      reset();
      return;
    }
    if (event.key === "Shift" || event.key === "CapsLock") return;   // Scanners press Shift for capitals
    // The time the key was pressed (not when this page got round to it), so typing during a slow page load is not a scan
    const now = event.timeStamp || performance.now();

    if (event.key === "Enter" || event.key === "Tab") {
      if (now < swallowEndUntil) {
        swallowEndUntil = 0;
        stop(event);
        return;
      }
      if (burst.length >= SETTINGS.minLength && now - lastAt <= SETTINGS.suffixGapMs) {
        stop(event);   // The scanner's Enter / Tab never submits, clicks or moves the focus
        finish();
        return;
      }
      reset();
      return;
    }

    const character = characterOf(event);
    if (character === null) {
      reset();
      return;
    }
    if (now - lastAt > SETTINGS.maxGapMs) reset();   // Too slow: typing, or a new scan starts here
    rememberField(event.target);
    burst.push(character);
    lastAt = now;
    if (burst.length >= SETTINGS.minLength) {
      stop(event);   // Clearly a scan now: the rest of it stays out of fields and page shortcuts
      clearTimeout(idleTimer);
      idleTimer = setTimeout(function () {
        swallowEndUntil = performance.now() + SETTINGS.suffixGapMs;
        finish();
      }, SETTINGS.idleEndMs);
    }
  }, true);

  return {
    settings: SETTINGS,
    add: add,
    /** The sales page: fn() is called whenever new codes are waiting. */
    setHandler: function (fn) {
      handler = fn;
      if (readQueue().length > 0) fn();
    },
    /** The oldest waiting code, or null. */
    next: function () {
      return readQueue()[0] || null;
    },
    /** A code was processed (added, or refused by the server): it leaves the queue. */
    done: function (id) {
      writeQueue(readQueue().filter(function (entry) { return entry.id !== id; }));
    },
  };
})();
