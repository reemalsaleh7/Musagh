/* Employee-only forms. Retain operation keys after uncertain network results. */
function employeePendingSlot(data) {
  return "musagh.employee.pending." + window.location.pathname + "." + data.operation + "."
    + (data.transfer_id || data.return_id || data.sale_line_id || "new");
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
async function employeeCall(data, mutating = false, pending = null) {
  const record = mutating ? (pending || employeePending(data)) : null;
  const result = await postJson("/api/employee.php", record ? { ...data, idempotency_key: record.key } : data);
  if (!result.ok) {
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
    if (busy) return;
    busy = true;
    const button = form.querySelector("[type=submit]");
    button.disabled = true;
    const data = { operation: form.dataset.operation, ...employeeFormData(form) };
    let succeeded = false;
    try {
      const result = await employeeCall(data, true);
      if (result) {
        succeeded = true;
        window.location.href = data.operation === "support_create" ? "/support.php?id=" + result.ticket_id : window.location.href;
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
  const cart = new Map();
  let quote = null;
  let pricing = false;
  let checkoutBusy = false;
  const discount = document.getElementById("sale-discount");
  const checkout = document.getElementById("sale-checkout");
  const retryButton = document.getElementById("sale-retry");
  const checkoutSlot = employeePendingSlot({ operation: "checkout" });
  let lastCheckout = null;
  try { lastCheckout = JSON.parse(sessionStorage.getItem(checkoutSlot)); } catch {}
  retryButton.hidden = !lastCheckout;
  const money = fils => (Number(fils) / 1000).toFixed(3) + " " + tx("د.ب", "BHD");
  const request = () => ({ item_ids: Array.from(cart.keys()), discount_bhd: discount.value.trim() || "0" });
  function renderCart() {
    const body = document.getElementById("sale-cart");
    body.replaceChildren();
    Array.from(cart.values()).forEach(item => {
      const row = document.createElement("tr");
      const line = quote && quote.lines.find(x => Number(x.item_id) === Number(item.id));
      const values = [item.code + " · " + item.karat + "K" + (line ? " · " + money(line.karat_rate_fils) + "/g" : ""), (Number(item.weight_mg) / 1000).toFixed(3) + " g"];
      for (const field of ["gold_fils", "making_fils", "fees_fils", "discount_fils", "vat_fils", "total_fils"]) {
        values.push(line ? money(line[field]) : "—");
      }
      values.forEach(value => { const cell = document.createElement("td"); cell.textContent = value; row.append(cell); });
      const cell = document.createElement("td");
      const remove = document.createElement("button");
      remove.type = "button";
      remove.className = "button button-outline button-small";
      remove.textContent = tx("إزالة", "Remove");
      remove.addEventListener("click", () => { cart.delete(Number(item.id)); quote = null; renderCart(); refreshPrice(); });
      cell.append(remove); row.append(cell); body.append(row);
    });
    document.getElementById("sale-total").textContent = quote
      ? tx("الإجمالي: ", "Total: ") + money(quote.totals.total_fils) + " · " + quote.rate_source + " · " + quote.rate_updated_at : "";
    const status = quote && quote.approval ? quote.approval.status : "";
    const labels = { pending: ["بانتظار المدير", "Awaiting manager"], approved: ["تمت الموافقة", "Approved"], rejected: ["مرفوض", "Rejected"], used: ["مستخدمة", "Used"] };
    document.getElementById("sale-approval").textContent = !quote ? "" : quote.needs_approval
      ? tx("الخصم يتجاوز حد الفرع. ", "Discount exceeds the branch limit. ") + (labels[status] ? tx(...labels[status]) : tx("يلزم اعتماد المدير", "Manager approval required"))
      : tx("الخصم ضمن حد الفرع", "Discount is within the branch limit");
    document.getElementById("sale-request-discount").hidden = !quote || !quote.needs_approval || ["pending", "approved"].includes(status);
  }
  async function refreshPrice() {
    if (pricing || cart.size === 0) { renderCart(); return; }
    pricing = true;
    const input = request();
    try {
      const result = await employeeCall({ operation: "quote", ...input });
      // An older response must not price a cart the user has already changed.
      if (JSON.stringify(input) === JSON.stringify(request())) quote = result;
    } finally { pricing = false; renderCart(); }
  }
  async function addCode(code) {
    const result = await employeeCall({ operation: "scan", code });
    if (!result) return;
    if (cart.has(Number(result.item.id))) { showToast(errorMessage("DUPLICATE_ITEM"), "error"); return; }
    cart.set(Number(result.item.id), result.item);
    quote = null;
    renderCart();
    await refreshPrice();
  }
  scanForm.addEventListener("submit", async event => {
    event.preventDefault();
    const input = scanForm.elements.code;
    await addCode(input.value.trim());
    input.focus(); input.select();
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
  discount.addEventListener("input", () => { quote = null; renderCart(); });
  document.getElementById("sale-price").addEventListener("click", refreshPrice);
  document.getElementById("sale-request-discount").addEventListener("click", async () => {
    if (!quote) return;
    const result = await employeeCall({ operation: "discount_request", ...request(), quote_key: quote.quote_key, note: "" }, true);
    if (result) await refreshPrice();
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
      const result = await employeeCall(data, true, lastCheckout);
      if (result) { succeeded = true; window.location.href = "/invoice.php?id=" + result.sale_id; }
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
    if (!quote) { showToast(errorMessage("QUOTE_REQUIRED"), "error"); return; }
    await submitCheckout({ operation: "checkout", ...request(), quote_key: quote.quote_key,
      approval_id: quote.approval && quote.approval.status === "approved" ? quote.approval.id : null, ...employeeFormData(checkout) });
  });
  retryButton.addEventListener("click", async () => { if (lastCheckout) await submitCheckout(lastCheckout.data, lastCheckout); });
  document.addEventListener("languagechange", renderCart);
}
