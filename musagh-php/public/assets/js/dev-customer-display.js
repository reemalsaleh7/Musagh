/*
 * DEVELOPMENT-ONLY harness for the customer display (see dev-customer-display.php).
 * Each tab is an independent cashier: its own cart, its own display (CustomerDisplay keeps a per-tab context).
 * The cart is kept in this tab's sessionStorage, so a refresh keeps cashier and display in step; it is cleared
 * when the sale is cancelled or completed. Nothing is saved as a sale.
 */

const CART_STORAGE_KEY = "musagh_dev_display_cart";
let cartCodes = [];

function formatFils(fils) {
  const text = String(Math.abs(fils)).padStart(4, "0");
  return (fils < 0 ? "-" : "") + text.slice(0, -3).replace(/\B(?=(\d{3})+(?!\d))/g, ",") + "." + text.slice(-3);
}

function saveCart() {
  try {
    sessionStorage.setItem(CART_STORAGE_KEY, JSON.stringify({ codes: cartCodes, discount: document.getElementById("discount").value }));
  } catch { /* the cart still works until a refresh */ }
}

function loadCart() {
  try {
    const saved = JSON.parse(sessionStorage.getItem(CART_STORAGE_KEY) || "null");
    if (saved && Array.isArray(saved.codes)) {
      cartCodes = saved.codes.filter(function (code) { return typeof code === "string"; });
      document.getElementById("discount").value = saved.discount || "";
    }
  } catch { /* start empty */ }
}

function emptyCart() {
  cartCodes = [];
  document.getElementById("discount").value = "";
  saveCart();
  showCart(null);
}

function showCart(quotation) {
  const body = document.getElementById("cart-rows");
  body.innerHTML = "";
  // The display data has no item codes; the lines come back in the same order as this tab's cart codes
  const shownCodes = cartCodes.slice();
  (quotation ? quotation.lines : []).forEach(function (line, lineIndex) {
    const code = shownCodes[lineIndex];
    const row = document.createElement("tr");
    [code, tx(line.type_ar, line.type_en), line.karat + "K", formatFils(line.weight_mg), formatFils(line.karat_rate_fils),
     formatFils(line.gold_fils), formatFils(line.making_fils), formatFils(line.fees_fils), formatFils(line.discount_fils),
     formatFils(line.vat_fils), formatFils(line.total_fils)].forEach(function (text, index) {
      const cell = document.createElement("td");
      cell.textContent = text;
      if (index > 1) cell.className = "num ltr";
      row.appendChild(cell);
    });
    const removeCell = document.createElement("td");
    const remove = document.createElement("button");
    remove.type = "button";
    remove.className = "button button-ghost button-small danger-text";
    remove.textContent = "×";
    remove.setAttribute("aria-label", tx("إزالة ", "Remove ") + code);
    remove.addEventListener("click", function () { changeCart(cartCodes.filter(function (other) { return other !== code; })); });
    removeCell.appendChild(remove);
    row.appendChild(removeCell);
    body.appendChild(row);
  });
  document.getElementById("cart-total").textContent = formatFils(quotation ? quotation.totals.total_fils : 0);
}

/** Sends the new cart; keeps it only if the server accepted it (e.g. an unknown code is refused). */
async function changeCart(newCodes) {
  const result = await CustomerDisplay.publish(newCodes, document.getElementById("discount").value.trim());
  if (result.stale) return;   // A newer change was sent meanwhile
  if (!result.ok) {
    showToast(errorMessage(result.data.error) + (result.data.code ? " (" + result.data.code + ")" : ""), "error", "dev-display");
    return;
  }
  cartCodes = newCodes;
  saveCart();
  showCart(result.data.quotation);
}

const STATUS_TEXTS = {
  open: ["شاشة العميل متصلة بهذا التبويب", "Customer display connected to this tab", "badge-success"],
  closed: ["شاشة العميل غير مفتوحة لهذا التبويب", "No customer display for this tab", "badge-neutral"],
  moved: ["انتقلت شاشة العميل إلى تبويب آخر", "The customer display moved to another tab", "badge-warning"],
  duplicate: ["تبويب منسوخ: له سلة مستقلة ولا شاشة بعد", "Duplicated tab: its own cart, no display yet", "badge-warning"],
};

function showDisplayStatus(status) {
  const texts = STATUS_TEXTS[status] || STATUS_TEXTS.closed;
  const badge = document.getElementById("display-status");
  badge.className = "badge " + texts[2];
  badge.dataset.ar = texts[0];
  badge.dataset.en = texts[1];
  badge.textContent = tx(texts[0], texts[1]);
  if (status === "open") {
    changeCart(cartCodes);   // After a refresh: the display shows exactly this tab's cart again
  } else if (status === "moved" || status === "duplicate") {
    showToast(tx(texts[0], texts[1]) + ". " + tx("افتح شاشة عميل لهذا التبويب إذا لزم.", "Open a customer display for this tab if needed."), "error", "dev-display-status");
  }
}

document.getElementById("open-display").addEventListener("click", async function () {
  const result = await CustomerDisplay.open();
  if (!result.ok) {
    showToast(result.data.error === "POPUP_BLOCKED"
      ? tx("المتصفح منع فتح النافذة. اسمح بالنوافذ المنبثقة لهذا الموقع.", "The browser blocked the window. Allow pop-ups for this site.")
      : errorMessage(result.data.error), "error", "dev-display");
  }
  // On success the "open" status (showDisplayStatus) sends the complete current cart
});

document.getElementById("add-item-form").addEventListener("submit", function (event) {
  event.preventDefault();
  const input = document.getElementById("item-code");
  const code = input.value.trim().toUpperCase();
  input.value = "";
  if (code && !cartCodes.includes(code)) changeCart(cartCodes.concat([code]));
});

document.getElementById("discount").addEventListener("change", function () { changeCart(cartCodes); });

document.getElementById("cancel-sale").addEventListener("click", async function () {
  const result = await CustomerDisplay.cancel();
  if (result.ok || !CustomerDisplay.isOpen()) {
    emptyCart();
    showToast(tx("أُلغي البيع", "Sale cancelled"), "success", "dev-display");
  } else {
    showToast(errorMessage(result.data.error), "error", "dev-display");
  }
});

async function simulateEnd(outcome) {
  const result = await CustomerDisplay.post("/api/customer-display/dev-complete-sale.php", { seq: CustomerDisplay.nextSeq(), outcome: outcome });
  if (result.ok) {
    emptyCart();
    showToast(tx("تمت المحاكاة: البيع مكتمل (لم يُحفظ شيء)", "Simulated: sale completed (nothing was saved)"), "success", "dev-display");
  } else {
    // The cart and the customer display stay as they were
    showToast(errorMessage(result.data.error), "error", "dev-display");
  }
}

document.getElementById("complete-sale").addEventListener("click", function () { simulateEnd("success"); });
document.getElementById("fail-sale").addEventListener("click", function () { simulateEnd("failure"); });

loadCart();
CustomerDisplay.listen(showDisplayStatus);   // After loadCart: a replayed "open" status re-sends the restored cart
