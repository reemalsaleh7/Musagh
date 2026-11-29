/* Employee-only forms. Retain operation keys after uncertain network results. */
function employeePendingSlot(data) {
  return "musagh.employee.pending." + window.location.pathname + "." + data.operation + "."
    + (data.transfer_id || data.return_id || data.sale_line_id || data.ticket_id || data.item_id || "new");
}
const employeePendingMemory = new Map();
function employeePending(data) {
  const slot = employeePendingSlot(data);
  const signature = JSON.stringify(data);
  let pending = employeePendingMemory.get(slot);
  try { pending = pending || JSON.parse(sessionStorage.getItem(slot)); } catch {}
  if (!pending || pending.signature !== signature) {
    const bytes = new Uint8Array(16);
    crypto.getRandomValues(bytes);
    pending = { signature, data, key: Array.from(bytes, b => b.toString(16).padStart(2, "0")).join("") };
    try { sessionStorage.setItem(slot, JSON.stringify(pending)); } catch {}
  }
  employeePendingMemory.set(slot, pending);
  return pending;
}
function employeeClearPending(data) {
  const slot = employeePendingSlot(data);
  employeePendingMemory.delete(slot);
  try { sessionStorage.removeItem(slot); } catch {}
}
function employeeFormData(form) {
  const data = Object.fromEntries(new FormData(form));
  form.querySelectorAll("input[type=checkbox]").forEach(input => { data[input.name] = input.checked; });
  return data;
}
// send: postJson, or (sales page) CustomerDisplay.request, which also updates this tab's customer display
async function employeeCall(data, mutating = false, pending = null, send = postJson, onError = null) {
  const record = mutating ? (pending || employeePending(data)) : null;
  const result = await send("/api/employee.php", record ? { ...data, idempotency_key: record.key } : data);
  if (!result.ok) {
    if (onError) onError(result.data.error);
    showToast(errorMessage(result.data.error), "error");
    return null;
  }
  if (record) employeeClearPending(data);
  return result.data;
}
document.querySelectorAll("form.employee-operation").forEach(form => {
  let busy = false;
  form.addEventListener("submit", async event => {
    event.preventDefault();
    if (form.dataset.confirm === "photo" && !window.confirm(tx("إزالة صورة القطعة؟", "Remove this item's photo?"))) return;
    if (busy) return;
    busy = true;
    const button = form.querySelector("[type=submit]");
    button.disabled = true;
    const data = { operation: form.dataset.operation, ...employeeFormData(form) };
    const errorBox = form.querySelector("[data-operation-error]");
    if (errorBox) errorBox.textContent = "";
    let succeeded = false;
    try {
      const result = await employeeCall(data, true, null, postJson, code => {
        if (errorBox) errorBox.textContent = errorMessage(code);
      });
      if (result) {
        succeeded = true;
        window.location.href = data.operation === "support_create" ? "/support.php?id=" + result.ticket_id + "&created=1"
          : data.operation === "support_reply" ? "/support.php?id=" + result.ticket_id + "&sent=" + result.reply_id + "#reply-" + result.reply_id
          : window.location.href;   // the server saved it
        return;
      }
    } finally {
      if (!succeeded) {
        busy = false;
        button.disabled = false;
      }
    }
  });
});

const scanForm = document.getElementById("sale-scan");
if (scanForm) {
  // Customer display of THIS tab (customer-display-cashier.js). Quotes and checkout go through it so the
  // server shows the same calculation on the display; without an open display they are plain requests.
  const display = document.getElementById("sale-display-open") && typeof CustomerDisplay !== "undefined" ? CustomerDisplay : null;
  const sendSales = (url, body) => (display ? display.request(url, body) : postJson(url, body));   // Looked up at call time
  const cart = new Map();
  let quote = null;
  let pricing = false;
  let pricingAgain = false;   // The cart changed while a quote was being calculated
  let discountTimer = null;
  let checkoutBusy = false;
  // Discount of the CURRENT item only (the item scanned or rescanned last = the last item of the cart).
  // Each item keeps its own discount; nothing is spread over the cart or moved to another item.
  const discount = document.getElementById("sale-discount");
  const discountItem = document.getElementById("sale-discount-item");
  const approvalLine = document.getElementById("sale-approval");
  const feedbackLine = document.getElementById("sale-feedback");
  const requestButton = document.getElementById("sale-request-discount");
  let requestBusy = false;
  let feedbackTimer = null;
  let approvalTimer = null;
  /** A new number for each scan of an item: part of its approval key, so a rescan never revives an old approval. */
  function newScanId() {
    const bytes = new Uint8Array(12);
    crypto.getRandomValues(bytes);
    return Array.from(bytes, b => b.toString(16).padStart(2, "0")).join("");
  }
  const currentItem = () => (cart.size > 0 ? Array.from(cart.values())[cart.size - 1] : null);
  // The cart is kept for THIS tab only, so a refreshed tab and its customer display still match
  const cartSlot = "musagh.sales.cart." + window.location.pathname;
  function saveCart() {
    try { sessionStorage.setItem(cartSlot, JSON.stringify({ items: Array.from(cart.values()) })); } catch {}
  }
  function forgetCart() {
    try { sessionStorage.removeItem(cartSlot); } catch {}
  }
  try {
    const saved = JSON.parse(sessionStorage.getItem(cartSlot));
    if (saved && Array.isArray(saved.items)) {
      saved.items.forEach(item => cart.set(Number(item.id), Object.assign({ discount: "0" }, item, { scan: /^[0-9a-f]{24}$/.test(item.scan || "") ? item.scan : newScanId() })));
    }
  } catch {}
  /** Staff message with a meaning colour: "success" (green), "warning" (amber), "error" (red). */
  function setTone(element, tone, ar, en) {
    element.dataset.tone = tone || "";
    element.dataset.ar = ar || "";
    element.dataset.en = en || "";
    element.textContent = ar || en ? tx(ar, en) : "";
  }
  /** Result of an action (request sent, request failed...): shown a few seconds, approval states stay in approvalLine. */
  function feedback(tone, ar, en) {
    clearTimeout(feedbackTimer);
    setTone(feedbackLine, tone, ar, en);
    if (tone !== "error") feedbackTimer = setTimeout(() => setTone(feedbackLine, "", "", ""), 6000);
  }
  /** The discount field always shows the current item's own discount and its code. */
  function showCurrentDiscount() {
    const item = currentItem();
    discount.disabled = !item;
    const value = item ? item.discount || "0" : "0";
    if (discount.value !== value) discount.value = value;   // Not while it already matches (the cursor stays)
    discountItem.textContent = item ? item.code : "—";
  }
  /** Empty cart or cancelled sale: the customer display goes back to the welcome screen. */
  function showWelcomeOnDisplay() {
    if (display && display.isOpen()) display.cancel();
  }
  const checkout = document.getElementById("sale-checkout");
  const retryButton = document.getElementById("sale-retry");
  const checkoutSlot = employeePendingSlot({ operation: "checkout" });
  let lastCheckout = null;
  try { lastCheckout = JSON.parse(sessionStorage.getItem(checkoutSlot)); } catch {}
  retryButton.hidden = !lastCheckout;
  const money = fils => (Number(fils) / 1000).toFixed(3).replace(/\B(?=(\d{3})+(?!\d))/g, ",") + " " + tx("د.ب", "BHD");
  const validAmount = text => /^(?:\d{1,9}(\.\d{1,3})?)?$/.test(text.trim());
  const request = () => ({
    item_ids: Array.from(cart.keys()),
    line_discounts: Array.from(cart.values()).map(item => ({
      item_id: Number(item.id), discount_bhd: validAmount(item.discount || "0") ? (item.discount || "0").trim() || "0" : "0", scan_id: item.scan,
    })),
  });
  // quote: the server's answer for the cart AS IT IS NOW (the only one checkout and approval requests may use).
  // lastQuote: the last valid answer. While a new price is on its way, or when an update failed, its prices stay on
  // screen, clearly marked "not updated", instead of being wiped.
  let lastQuote = null;
  let priceProblem = "";   // Error code of the last failed price update ("" = none)
  const shownQuote = () => quote || lastQuote;
  const lineOf = item => shownQuote() && item ? shownQuote().lines.find(x => Number(x.item_id) === Number(item.id)) || null : null;
  const priceState = document.getElementById("sale-price-state");
  const approvalStatus = line => (line && line.approval ? line.approval.status : "");
  /**
   * Green, amber or red state of one line's discount, from the SERVER's quote only (null: nothing to say).
   * A saved request is not an approval: it stays amber until the manager decides.
   */
  function discountState(line) {
    if (!line || line.discount_fils === 0) return null;
    if (!line.needs_approval) return ["success", "طُبّق الخصم على هذه القطعة (ضمن حد الفرع).", "Discount applied to this item (within the branch limit)."];
    const status = approvalStatus(line);
    if (status === "approved") return ["success", "تمت الموافقة على الخصم.", "The discount was approved."];
    if (status === "pending") return ["warning", "تم إرسال الطلب — بانتظار موافقة المدير.", "Request sent — waiting for the manager's approval."];
    if (status === "rejected") {
      const reason = line.approval.decision_reason ? ": " + line.approval.decision_reason : ".";
      return ["error", "تم رفض الخصم" + reason, "The discount was rejected" + reason];
    }
    return ["warning", "الخصم يتجاوز الحد المسموح. يلزم اعتماد المدير.", "The discount is above the allowed limit. Manager approval is required."];
  }
  const selected = new Set();   // Items ticked for "remove selected"
  const selectAll = document.getElementById("sale-select-all");
  const removeSelectedButton = document.getElementById("sale-remove-selected");
  const emptyButton = document.getElementById("sale-empty");
  function renderCart() {
    const body = document.getElementById("sale-cart");
    body.replaceChildren();
    selected.forEach(id => { if (!cart.has(id)) selected.delete(id); });
    Array.from(cart.values()).forEach(item => {
      const row = document.createElement("tr");
      const pick = document.createElement("td");
      const box = document.createElement("input");
      box.type = "checkbox";
      box.className = "sale-pick";
      box.checked = selected.has(Number(item.id));
      box.setAttribute("aria-label", tx("تحديد ", "Select ") + item.code);
      box.addEventListener("change", () => { box.checked ? selected.add(Number(item.id)) : selected.delete(Number(item.id)); showSelection(); });
      pick.append(box); row.append(pick);
      const line = lineOf(item);
      row.className = (item === currentItem() ? "sale-row-current" : "") + (line && !quote ? " sale-row-stale" : "");
      const values = [item.code + " · " + item.karat + "K" + (line ? " · " + money(line.karat_rate_fils) + "/g" : ""), (Number(item.weight_mg) / 1000).toFixed(3) + " g"];
      for (const field of ["gold_fils", "making_fils", "fees_fils", "discount_fils", "vat_fils", "total_fils"]) {
        values.push(line ? money(line[field]) : "—");
      }
      values.forEach((value, index) => {
        const cell = document.createElement("td");
        cell.textContent = value;
        const state = index === 5 ? discountState(line) : null;   // The discount column shows its approval state
        if (state && state[0] !== "success") {
          const badge = document.createElement("span");
          badge.className = "sale-badge";
          badge.dataset.tone = state[0];
          badge.textContent = state[0] === "error" ? tx("مرفوض", "Rejected") : approvalStatus(line) === "pending" ? tx("بانتظار المدير", "Awaiting manager") : tx("يحتاج موافقة", "Needs approval");
          cell.append(" ", badge);
        }
        row.append(cell);
      });
      const cell = document.createElement("td");
      const remove = document.createElement("button");
      remove.type = "button";
      remove.className = "button button-outline button-small";
      remove.textContent = tx("إزالة", "Remove");
      remove.addEventListener("click", () => removeItems([Number(item.id)]));
      cell.append(remove); row.append(cell); body.append(row);
    });
    showSelection();
    const shown = shownQuote();
    const allPriced = shown && Array.from(cart.keys()).every(id => shown.lines.some(x => Number(x.item_id) === id));
    document.getElementById("sale-total").textContent = shown && cart.size > 0
      ? tx("الإجمالي: ", "Total: ") + (allPriced ? money(shown.totals.total_fils) : "—") + " · " + shown.rate_source + " · " + shown.rate_updated_at
        + (quote ? "" : tx(" (لم يُحدَّث)", " (not updated)")) : "";
    // Price state: up to date, being updated, or failed (the last valid prices stay, marked, and checkout waits)
    if (cart.size === 0 || quote) setTone(priceState, "", "", "");
    else if (priceProblem === "DISCOUNT_FORMAT") setTone(priceState, "error", "لم يُحدَّث السعر: اكتب مبلغ الخصم بالدينار، مثل 5 أو 2.500. الأسعار المعروضة هي آخر أسعار صحيحة، ولا يمكن إتمام البيع قبل تحديثها.",
      "Price not updated: type the discount in BHD, e.g. 5 or 2.500. The prices shown are the last valid ones; the sale cannot be recorded until they are updated.");
    else if (priceProblem) {
      const reason = errorMessage(priceProblem);
      setTone(priceState, "error", "لم يُحدَّث السعر: " + reason + " الأسعار المعروضة هي آخر أسعار صحيحة، ولا يمكن إتمام البيع قبل تحديثها.",
        "Price not updated: " + reason + " The prices shown are the last valid ones; the sale cannot be recorded until they are updated.");
    } else setTone(priceState, "updating", "جارٍ تحديث السعر…", "Updating the price…");
    // Approval state of the CURRENT item (stays on screen), plus a note about other items still waiting.
    // Only from an up-to-date quote: a request or an approval never refers to a price that is not current.
    const currentLine = quote ? lineOf(currentItem()) : null;
    const state = discountState(currentLine);
    const others = quote ? quote.lines.filter(x => x !== currentLine && x.needs_approval && approvalStatus(x) !== "approved")
      .map(x => (cart.get(Number(x.item_id)) || {}).code).filter(Boolean) : [];
    const othersText = others.length > 0 ? [" · قطع أخرى تحتاج موافقة: " + others.join("، "), " · Other items need approval: " + others.join(", ")] : ["", ""];
    if (state) setTone(approvalLine, state[0], state[1] + othersText[0], state[2] + othersText[1]);
    else if (others.length > 0) setTone(approvalLine, "warning", othersText[0].slice(3), othersText[1].slice(3));
    else setTone(approvalLine, "", "", "");
    const status = approvalStatus(currentLine);
    requestButton.hidden = !currentLine || !currentLine.needs_approval || ["pending", "approved"].includes(status);
    const noteField = document.getElementById("sale-discount-note-field");
    if (noteField) noteField.hidden = requestButton.hidden;
    requestButton.disabled = requestBusy;
    showCurrentDiscount();
    // While a request waits for the manager, the price and approval state are checked again every few seconds
    const waiting = quote && quote.lines.some(x => approvalStatus(x) === "pending");
    if (waiting && !approvalTimer) approvalTimer = setInterval(refreshPrice, 5000);
    if (!waiting && approvalTimer) { clearInterval(approvalTimer); approvalTimer = null; }
  }
  function showSelection() {
    selectAll.checked = cart.size > 0 && selected.size === cart.size;
    selectAll.indeterminate = selected.size > 0 && selected.size < cart.size;
    selectAll.disabled = cart.size === 0;
    removeSelectedButton.disabled = selected.size === 0;
    emptyButton.disabled = cart.size === 0;
    removeSelectedButton.querySelector("[data-count]").textContent = selected.size > 0 ? " (" + selected.size + ")" : "";
  }
  /** Removes items from the cart, then prices it again (the customer display follows; empty cart: welcome screen). */
  function removeItems(ids) {
    ids.forEach(id => { cart.delete(id); selected.delete(id); });
    quote = null;
    saveCart();
    renderCart();
    refreshPrice();
  }
  /** Prices the whole cart on the server; the same answer is shown on this tab's customer display. */
  async function refreshPrice() {
    if (cart.size === 0) { quote = null; lastQuote = null; priceProblem = ""; renderCart(); showWelcomeOnDisplay(); return; }
    if (Array.from(cart.values()).some(item => !validAmount(item.discount || "0"))) {
      quote = null;   // Never priced with a different discount than the one on screen
      priceProblem = "DISCOUNT_FORMAT";
      renderCart();
      return;
    }
    if (pricing) { pricingAgain = true; return; }   // Priced again as soon as the current answer arrives
    pricing = true;
    const input = request();
    try {
      const result = await sendSales("/api/employee.php", { operation: "quote", ...input });
      // An older response must not price a cart the user has already changed.
      if (JSON.stringify(input) === JSON.stringify(request())) {
        if (result.ok && Array.isArray(result.data.lines)) {
          quote = result.data;
          lastQuote = result.data;
          priceProblem = "";
        } else {
          quote = null;   // Not updated: the last valid prices stay on screen, marked, and checkout waits
          priceProblem = (result.data && result.data.error) || "NETWORK";
        }
      }
    } finally {
      pricing = false;
      renderCart();
      if (pricingAgain) { pricingAgain = false; refreshPrice(); }
    }
  }
  /**
   * Adds one item by its code (the server checks branch, permission and availability; the cart refuses duplicates).
   * Resolves as soon as the cart is updated; the price (and the customer display) follows without waiting,
   * so the next scanned item can be checked meanwhile.
   */
  async function addItem(code) {
    const result = await employeeCall({ operation: "scan", code });   // Server: branch, permission, availability
    if (!result) {
      feedback("error", "تعذّرت إضافة القطعة " + code + ".", "Could not add item " + code + ".");
      return;
    }
    const id = Number(result.item.id);
    // Already in the cart (a repeat scan): not added twice and no notice. It becomes the current item again,
    // its discount goes back to zero and it gets a new scan number, so its earlier request or approval no longer applies.
    cart.delete(id);
    cart.set(id, Object.assign({}, result.item, { discount: "0", scan: newScanId() }));
    quote = null;
    saveCart();
    renderCart();
    refreshPrice();
  }
  // Every code (scanner on any page, typed code, search result) goes through this tab's scan queue
  // (scanner.js) and is added one at a time, in order. A code leaves the queue only once the cart is saved,
  // so a code scanned while a page changes or while the server answers is never lost.
  const scanner = typeof MusaghScanner !== "undefined" ? MusaghScanner : null;
  let processingScans = false;
  async function processScans() {
    if (processingScans || !scanner) return;
    processingScans = true;
    const handled = new Set();
    try {
      let entry;
      while ((entry = scanner.next()) && !handled.has(entry.id)) {
        handled.add(entry.id);
        await addItem(entry.code);
        scanner.done(entry.id);
      }
    } finally {
      processingScans = false;
    }
  }
  const addCode = code => { if (!code) return; scanner ? scanner.add(code) : addItem(code); };
  scanForm.addEventListener("submit", event => {
    event.preventDefault();
    const input = scanForm.elements.code;
    addCode(input.value.trim());
    input.focus(); input.select();
  });
  selectAll.addEventListener("change", () => {
    cart.forEach((item, id) => { selectAll.checked ? selected.add(id) : selected.delete(id); });
    renderCart();
  });
  removeSelectedButton.addEventListener("click", () => {
    if (selected.size > 0) removeItems(Array.from(selected));
  });
  emptyButton.addEventListener("click", () => {
    if (cart.size === 0 || !window.confirm(tx("إفراغ السلة وإزالة كل القطع منها؟", "Empty the cart and remove all its items?"))) return;
    removeItems(Array.from(cart.keys()));
    scanForm.elements.code.focus();
  });
  document.getElementById("sale-search").addEventListener("click", async () => {
    const result = await employeeCall({ operation: "search", search: scanForm.elements.code.value.trim() });
    const area = document.getElementById("sale-search-results");
    area.replaceChildren();
    if (!result) return;
    if (result.items.length === 0) area.textContent = tx("لا توجد قطع مطابقة", "No matching items");
    result.items.forEach(item => {
      const button = document.createElement("button");
      button.type = "button"; button.className = "button button-outline";
      button.textContent = item.code + " · " + (getLanguage() === "ar" ? item.description_ar : item.description_en);
      button.addEventListener("click", () => addCode(item.code)); area.append(button);
    });
  });
  // The discount typed is the CURRENT item's; it is priced again shortly after typing stops (once it looks like an amount)
  discount.addEventListener("input", () => {
    const item = currentItem();
    if (!item) return;
    item.discount = discount.value;
    quote = null;   // The shown price is no longer valid: checkout waits for the new quote
    saveCart();
    renderCart();
    clearTimeout(discountTimer);
    // Checked when typing stops (a scanner's characters that briefly land here are taken out at once by scanner.js)
    // refreshPrice() also handles a wrong amount (shown in red, last valid prices kept, checkout waits)
    discountTimer = setTimeout(refreshPrice, 600);
  });
  document.getElementById("sale-cancel").addEventListener("click", () => {
    if (cart.size > 0 && !window.confirm(tx("إلغاء البيع الحالي وإفراغ السلة؟", "Cancel the current sale and empty the cart?"))) return;
    clearTimeout(discountTimer);
    cart.clear();
    quote = null;
    forgetCart();
    setTone(feedbackLine, "", "", "");
    renderCart();
    showWelcomeOnDisplay();
    scanForm.elements.code.focus();
  });
  if (display) {
    const openButton = document.getElementById("sale-display-open");
    const closeButton = document.getElementById("sale-display-close");
    const statusLabels = {
      open: ["شاشة العميل متصلة", "Customer display connected"],
      closed: ["شاشة العميل مغلقة", "Customer display closed"],
      moved: ["شاشة العميل انتقلت إلى تبويب آخر", "The customer display moved to another tab"],
      duplicate: ["هذا تبويب منسوخ: افتح شاشة عميل خاصة به", "This is a duplicated tab: open its own customer display"],
    };
    let displayStatus = "closed";
    const showDisplayStatus = () => {
      const label = document.getElementById("sale-display-status");
      label.textContent = tx(...(statusLabels[displayStatus] || statusLabels.closed));
      label.dataset.status = displayStatus;
      closeButton.hidden = displayStatus !== "open";
    };
    showDisplayStatus();
    openButton.addEventListener("click", async () => {
      const result = await display.open();   // Directly in the click handler (pop-up blockers)
      if (!result.ok) showToast(errorMessage(result.data.error), "error");
    });
    closeButton.addEventListener("click", () => display.close());
    document.addEventListener("languagechange", showDisplayStatus);

    // Another device (iPad) on the same Wi-Fi: a QR code made in this browser (qr-code.js, no external service)
    // with a one-time link that works for a few minutes. Once the device uses it, the code is hidden.
    const device = {
      panel: document.getElementById("sale-device"), qr: document.getElementById("sale-device-qr"),
      link: document.getElementById("sale-device-link"), state: document.getElementById("sale-device-state"),
      renew: document.getElementById("sale-device-new"), timer: null, checker: null, until: 0, phase: "",
    };
    const deviceTexts = {
      waiting: s => tx("بانتظار الجهاز… الرابط صالح لمدة ", "Waiting for the device… The link works for ") + s,
      ready: () => tx("تم ربط الجهاز. يجب أن تظهر على الآيباد شاشة الترحيب.", "Device linked. The iPad should now show the welcome screen."),
      expired: () => tx("انتهت صلاحية الرابط دون استخدامه. أنشئ رابطًا جديدًا.", "The link expired without being used. Create a new link."),
      lan: () => tx("ربط جهاز آخر يحتاج أحد أمرين: على هذا الجهاز تشغيل البرنامج بوضع الشبكة المحلية (أغلق الخادم وشغّل scripts\\start-app-lan.cmd)، أو على خادم الموقع عنوانًا يبدأ بـ https في الإعدادات (app_url).",
        "Linking another device needs either the local network mode on this computer (stop the server and run scripts\\start-app-lan.cmd) or, on the website's server, an https address in the settings (app_url)."),
    };
    function showDevicePhase(phase) {
      device.phase = phase;
      clearInterval(device.timer);
      const waiting = phase === "waiting";
      device.qr.hidden = !waiting;
      device.link.closest(".sale-device-field").hidden = !waiting;
      device.renew.hidden = phase !== "expired";
      device.state.dataset.phase = phase;
      if (!waiting) {
        clearInterval(device.checker);
        device.qr.replaceChildren();
        device.link.value = "";   // The one-time link is not kept on screen once used or expired
        device.state.textContent = phase ? deviceTexts[phase]() : "";
        return;
      }
      const tick = () => {
        const left = Math.max(0, Math.round((device.until - Date.now()) / 1000));
        if (left === 0) { showDevicePhase("expired"); return; }
        device.state.textContent = deviceTexts.waiting(Math.floor(left / 60) + ":" + String(left % 60).padStart(2, "0"));
      };
      tick();
      device.timer = setInterval(tick, 1000);
    }
    async function linkDevice() {
      device.panel.hidden = false;
      const result = await display.openOnDevice();
      if (!result.ok) {
        if (result.data.error === "LAN_NOT_ENABLED") { showDevicePhase("lan"); return; }
        device.panel.hidden = true;
        showToast(errorMessage(result.data.error), "error");
        return;
      }
      device.until = Date.now() + result.seconds * 1000;
      device.link.value = result.link;
      device.qr.replaceChildren(QrCode.svg(result.link));
      device.qr.firstChild.setAttribute("aria-label", tx("رمز QR لربط شاشة العميل", "QR code to link the customer display"));
      showDevicePhase("waiting");
      clearInterval(device.checker);
      device.checker = setInterval(display.checkDevice, 2000);   // Hide the code as soon as the device has used it
    }
    display.onDevice(status => {
      if (device.phase === "waiting" && (status === "ready" || status === "expired")) showDevicePhase(status);
    });
    display.listen(status => {
      displayStatus = status;
      showDisplayStatus();
      // Opened (or kept after a refresh): send the whole current cart, or the welcome screen
      if (status === "open") refreshPrice();
      if (status !== "open" && device.phase === "waiting") { device.panel.hidden = true; showDevicePhase(""); }
    });
    document.getElementById("sale-device-open").addEventListener("click", linkDevice);
    device.renew.addEventListener("click", linkDevice);
    document.getElementById("sale-device-hide").addEventListener("click", () => {
      if (device.phase === "waiting") showDevicePhase("");
      device.panel.hidden = true;
    });
    document.getElementById("sale-device-copy").addEventListener("click", async () => {
      try {
        await navigator.clipboard.writeText(device.link.value);
      } catch {
        device.link.select();
        document.execCommand("copy");
      }
      showToast(tx("تم نسخ الرابط", "Link copied"), "success");
    });
    document.addEventListener("languagechange", () => { if (device.phase && device.phase !== "waiting") showDevicePhase(device.phase); });
  }
  if (cart.size > 0) refreshPrice();
  renderCart();
  if (scanner) scanner.setHandler(processScans);   // Also processes codes scanned on another page before coming here
  document.getElementById("sale-price").addEventListener("click", refreshPrice);
  // Sends the manager a request for the CURRENT item's discount. "Request sent" is shown only after the server saved
  // it (the approval itself comes later). An answer for an item that was rescanned or changed meanwhile is ignored.
  requestButton.addEventListener("click", async () => {
    const item = currentItem();
    const line = lineOf(item);
    if (!item || !line || requestBusy) return;
    requestBusy = true;
    requestButton.disabled = true;
    const sentScan = item.scan;
    const sentDiscount = item.discount;
    try {
      const result = await employeeCall({ operation: "discount_request", ...request(), item_id: Number(item.id), line_key: line.line_key,
        note: (document.getElementById("sale-discount-note") || { value: "" }).value.trim().slice(0, 200) }, true);
      const same = cart.get(Number(item.id)) === item && item.scan === sentScan && item.discount === sentDiscount;
      if (!same) return;   // Rescanned or changed meanwhile: this answer belongs to an older discount
      if (result) {
        // No separate "sent" notice: the approval line shows the saved request (amber, waiting) from the server's
        // fresh quote just below, so the message is never duplicated and never looks like an approval.
        feedback("", "", "");
        const note = document.getElementById("sale-discount-note");
        if (note) note.value = "";   // sent with this request only
      } else {
        feedback("error", "لم يُرسل طلب الخصم. حاول مرة أخرى.", "The discount request was not sent. Try again.");
      }
    } finally {
      requestBusy = false;
      await refreshPrice();
    }
  });
  async function submitCheckout(data, pending = null) {
    if (checkoutBusy) return;
    checkoutBusy = true;
    checkout.querySelector("[type=submit]").disabled = true;
    retryButton.disabled = true;
    let succeeded = false;
    try {
      lastCheckout = pending || employeePending(data);
      retryButton.hidden = false;
      // Saved: the server shows "thank you" on this tab's display. Failed: the display keeps the quotation.
      const result = await employeeCall(data, true, lastCheckout, sendSales);
      if (result) { succeeded = true; forgetCart(); window.location.href = "/invoice.php?id=" + result.sale_id; }
    } finally {
      if (!succeeded) {
        checkoutBusy = false;
        checkout.querySelector("[type=submit]").disabled = false;
        retryButton.disabled = false;
      }
    }
  }
  checkout.addEventListener("submit", async event => {
    event.preventDefault();
    if (typeof pageIsOutdated === "function" && pageIsOutdated()) {
      feedback("error", "أعد تحميل الصفحة أولًا: تم تحديث البرنامج بعد فتحها.", "Reload the page first: the program was updated after it was opened.");
      return;
    }
    if (!quote) {
      feedback("error", "لا يمكن إتمام البيع قبل تحديث السعر. انتظر التحديث أو صحّح سبب الخطأ.", "The sale cannot be recorded before the price is updated. Wait for the update or fix the error.");
      showToast(errorMessage("QUOTE_REQUIRED"), "error");
      return;
    }
    if (quote.lines.some(x => x.needs_approval && approvalStatus(x) !== "approved")) {
      feedback("error", "لا يمكن إتمام البيع: يوجد خصم لم يوافق عليه المدير.", "Cannot record the sale: a discount has not been approved by the manager.");
      return;
    }
    // The server checks every discount and approval again; scanning never reaches this point (only this button does)
    const payment = employeeFormData(checkout);
    if (!["cash", "card", "bank_transfer"].includes(payment.payment_method)
        || (payment.payment_method !== "cash" && !(payment.payment_reference || "").trim())) {
      showToast(errorMessage("PAYMENT_INVALID"), "error");
      return;
    }
    await submitCheckout({ operation: "checkout", ...request(), quote_key: quote.quote_key, ...payment });
  });
  retryButton.addEventListener("click", async () => { if (lastCheckout) await submitCheckout(lastCheckout.data, lastCheckout); });
  document.addEventListener("languagechange", renderCart);
}
