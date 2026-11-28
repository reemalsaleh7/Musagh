/*
 * "Review before saving" table for Quick entry and Import.
 *
 *   addReviewRow(values)  adds one editable row
 *   getReviewRows()       reads all rows as plain objects
 *   checkReviewRows()     asks the server to check them (nothing is saved)
 *   saveReviewRows()      saves them; the server checks again and saves all or nothing
 *
 * The server is the one that decides; the table only shows what it says.
 * Needs item-types.js (for the type dropdowns) to be loaded first.
 */

const reviewSection = document.getElementById("items-review");
const reviewConfig = JSON.parse(reviewSection.dataset.config);
const reviewBody = document.getElementById("review-rows");
const checkButton = document.getElementById("review-check");
const saveButton = document.getElementById("review-save");
const ITEM_FIELDS = ["type", "karat", "weight_g", "cost_bhd", "description_ar", "description_en",
                     "supplier", "making_basis", "making_value", "fees_bhd"];
const FIELD_NAMES = {
  type: ["النوع", "Type"], karat: ["العيار", "Karat"], weight_g: ["الوزن", "Weight"],
  cost_bhd: ["تكلفة شراء القطعة", "Purchase cost per item"],
  description_ar: ["الوصف (عربي)", "Description (AR)"], description_en: ["الوصف (EN)", "Description (EN)"],
  supplier: ["المورد", "Supplier"], making_basis: ["المصنعية", "Making"], making_value: ["قيمة المصنعية", "Making value"],
  fees_bhd: ["الرسوم", "Fees"],
};

// True while a check or save request is running: stops double clicks sending it twice
let reviewRequestRunning = false;

// Keep the same key across uncertain network results and reloads in this tab.
// Successful saves clear it, so a later intentional batch may contain identical rows.
const registrationStorageKey = "musagh.registration.pending." + window.location.pathname;
let pendingRegistration = null;
try { pendingRegistration = JSON.parse(sessionStorage.getItem(registrationStorageKey)); } catch {}

function registrationKeyFor(rows) {
  const payload = JSON.stringify(rows);
  if (!pendingRegistration || pendingRegistration.payload !== payload
      || typeof pendingRegistration.key !== "string") {
    const bytes = new Uint8Array(16);
    crypto.getRandomValues(bytes);
    pendingRegistration = {
      key: Array.from(bytes, function (byte) { return byte.toString(16).padStart(2, "0"); }).join(""),
      payload: payload,
    };
    try { sessionStorage.setItem(registrationStorageKey, JSON.stringify(pendingRegistration)); } catch {}
  }
  return pendingRegistration.key;
}

function clearRegistrationKey() {
  pendingRegistration = null;
  try { sessionStorage.removeItem(registrationStorageKey); } catch {}
}

/** The item rows only (error message lines are separate rows in between). */
function getItemRows() {
  return Array.from(reviewBody.querySelectorAll("tr.item-row"));
}

/* ---------- Building rows ---------- */

function createSelect(name, options, value, emptyLabel) {
  const select = document.createElement("select");
  select.name = name;
  select.className = "form-input form-input-small";
  if (emptyLabel) {
    select.appendChild(createOption("", emptyLabel[0], emptyLabel[1]));
  }
  options.forEach(function (option) {
    if (option.label) {
      select.appendChild(createOption(option.value, option.label[0], option.label[1]));
    } else {
      const element = document.createElement("option");
      element.value = option.value;
      element.textContent = option.text;
      select.appendChild(element);
    }
  });
  select.value = value || "";
  return select;
}

function createInput(name, value, isLtr) {
  const input = document.createElement("input");
  input.name = name;
  input.className = "form-input form-input-small";
  input.value = value || "";
  if (isLtr) {
    input.dir = "ltr";
    input.inputMode = "decimal";
  }
  return input;
}

function createFieldCell(field, values) {
  const cell = document.createElement("td");
  let control;
  if (field === "type") {
    control = createTypeSelect(values.type);
  } else if (field === "karat") {
    const options = reviewConfig.karats.map(function (karat) { return { value: String(karat), text: karat + "K" }; });
    const given = values.karat ? String(values.karat).trim().replace(/k$/i, "") : "";
    // A karat from the file that is not supported (e.g. 14) stays visible, marked, so the row says what is wrong with it
    if (given !== "" && !options.some(function (option) { return option.value === given; })) {
      options.push({ value: given, label: [given + "K — غير مدعوم", given + "K — not supported"] });
    }
    control = createSelect(field, options, given, ["—", "—"]);
  } else if (field === "making_basis") {
    const options = Object.keys(reviewConfig.bases).map(function (key) { return { value: key, label: reviewConfig.bases[key] }; });
    control = createSelect(field, options, values.making_basis, ["افتراضي المحل", "Shop default"]);
  } else {
    const isNumber = ["weight_g", "cost_bhd", "making_value", "fees_bhd"].includes(field);
    control = createInput(field, values[field], isNumber);
  }
  const name = FIELD_NAMES[field];
  control.setAttribute("aria-label", tx(name[0], name[1]));
  cell.appendChild(control);
  return cell;
}

function addReviewRow(values) {
  if (getItemRows().length >= reviewConfig.max_rows) {
    showToast(errorMessage("TOO_MANY_ROWS"), "error");
    return;
  }
  const row = document.createElement("tr");
  row.className = "item-row";

  const numberCell = document.createElement("td");
  numberCell.className = "num row-number";
  row.appendChild(numberCell);

  ITEM_FIELDS.forEach(function (field) { row.appendChild(createFieldCell(field, values || {})); });

  const removeCell = document.createElement("td");
  const removeButton = document.createElement("button");
  removeButton.type = "button";
  removeButton.className = "button button-ghost button-icon danger-text";
  removeButton.textContent = "×";
  removeButton.setAttribute("aria-label", tx("إزالة الصف", "Remove row"));
  removeButton.addEventListener("click", function () {
    removeMessageLines(row);
    row.remove();
    refreshReviewTable();
  });
  removeCell.appendChild(removeButton);
  row.appendChild(removeCell);

  reviewBody.appendChild(row);
  refreshReviewTable();
}

function clearReviewRows() {
  reviewBody.innerHTML = "";
  refreshReviewTable();
}

/** Renumbers rows and updates the counter and empty message. */
function refreshReviewTable() {
  getItemRows().forEach(function (row, index) { row.cells[0].textContent = index + 1; });
  const count = getItemRows().length;
  document.getElementById("review-row-count").textContent = tx(count + " قطعة", count + " items");
  document.getElementById("review-empty").hidden = count > 0;
}

function getReviewRows() {
  return getItemRows().map(function (row) {
    const values = {};
    ITEM_FIELDS.forEach(function (field) { values[field] = row.querySelector("[name='" + field + "']").value.trim(); });
    return values;
  });
}

/* ---------- Showing the server's checks ---------- */

function showReviewMessage(text) {
  document.getElementById("review-message-text").textContent = text;
  document.getElementById("review-message").hidden = !text;
}

/** Removes the error / warning lines shown under a row. */
function removeMessageLines(row) {
  let next = row.nextElementSibling;
  while (next && next.classList.contains("row-message-line")) {
    const line = next;
    next = next.nextElementSibling;
    line.remove();
  }
}

function clearRowMessages() {
  reviewBody.querySelectorAll("[aria-invalid]").forEach(function (control) {
    control.removeAttribute("aria-invalid");
    control.removeAttribute("title");
  });
  reviewBody.querySelectorAll(".has-warning").forEach(function (control) { control.classList.remove("has-warning"); });
  reviewBody.querySelectorAll("tr.row-has-error").forEach(function (row) { row.classList.remove("row-has-error"); });
  reviewBody.querySelectorAll("tr.row-message-line").forEach(function (line) { line.remove(); });
}

/** A line under the row, e.g. "Weight: This field is required." (className: row-errors-line or row-warning-line) */
function addRowMessageLine(row, text, className) {
  const line = document.createElement("tr");
  line.className = "row-message-line " + className;
  const cell = document.createElement("td");
  cell.colSpan = ITEM_FIELDS.length + 2;
  cell.textContent = text;
  line.appendChild(cell);
  // Errors go directly under the row, warnings after them
  let after = row;
  while (after.nextElementSibling && after.nextElementSibling.classList.contains("row-message-line")) {
    after = after.nextElementSibling;
  }
  after.after(line);
}

/** Text for a purchase cost warning from the server. */
function costWarningText(warning) {
  const values = { value: warning.gold_value_bhd };
  return t(warning.cost_bhd === "cost_low" ? "warn.cost_low" : "warn.cost_high", values);
}

/**
 * Shows the server's answer: rowErrors { "0": { "weight_g": "required" } } and
 * rowWarnings { "2": { "cost_bhd": "cost_high", "gold_value_bhd": "95.400" } }.
 * Returns the number of rows with errors.
 */
function showRowMessages(rowErrors, rowWarnings) {
  clearRowMessages();
  const rows = getItemRows();
  Object.keys(rowErrors || {}).forEach(function (index) {
    const row = rows[Number(index)];
    if (!row) return;
    row.classList.add("row-has-error");
    const fieldErrors = rowErrors[index];
    // A karat that is not one of the supported ones gets its own message (not "choose a value" / "required")
    const message = function (field) {
      const control = row.querySelector("[name='" + field + "']");
      if (field === "karat" && fieldErrors[field] === "invalid_choice" && control && control.value !== "") {
        const list = reviewConfig.karats.join("، "), listEn = reviewConfig.karats.join(", ");
        return tx("عيار غير مدعوم (" + control.value + "K). العيارات المقبولة: " + list + ".",
          "Karat not supported (" + control.value + "K). Supported karats: " + listEn + ".");
      }
      return t("field." + fieldErrors[field]);
    };
    Object.keys(fieldErrors).forEach(function (field) {
      const control = row.querySelector("[name='" + field + "']");
      if (control) {
        control.setAttribute("aria-invalid", "true");
        control.title = message(field);
      }
    });
    addRowMessageLine(row, Object.keys(fieldErrors).map(function (field) {
      const name = FIELD_NAMES[field] || [field, field];
      return tx(name[0], name[1]) + ": " + message(field);
    }).join(" · "), "row-errors-line");
  });
  Object.keys(rowWarnings || {}).forEach(function (index) {
    const row = rows[Number(index)];
    if (!row) return;
    row.querySelector("[name='cost_bhd']").classList.add("has-warning");
    addRowMessageLine(row, costWarningText(rowWarnings[index]), "row-warning-line");
  });

  const errorCount = Object.keys(rowErrors || {}).length;
  showReviewMessage(errorCount === 0 ? "" : tx(
    "يوجد " + errorCount + " صف به أخطاء (باللون الأحمر، والسبب مكتوب تحت الصف). صحّحها ثم تحقق مرة أخرى.",
    errorCount + " row(s) have errors (in red, with the reason under the row). Correct them, then check again."
  ));
  return errorCount;
}

/* ---------- Check and save ---------- */

/** Disables Check and Save while a request runs, so a double click cannot send it twice. */
function setReviewBusy(isBusy) {
  reviewRequestRunning = isBusy;
  checkButton.disabled = isBusy;
  saveButton.disabled = isBusy;
}

async function checkReviewRows() {
  if (reviewRequestRunning) return;
  const rows = getReviewRows();
  if (rows.length === 0) { showToast(errorMessage("EMPTY_BATCH"), "error", "review-check"); return; }

  setReviewBusy(true);
  const result = await postJson("/api/inventory/check-items.php", { rows: rows });
  setReviewBusy(false);

  if (!result.ok) { showToast(errorMessage(result.data.error), "error", "review-check"); return; }
  const errorCount = showRowMessages(result.data.row_errors, result.data.row_warnings);
  const warningCount = Object.keys(result.data.row_warnings || {}).length;
  if (errorCount > 0) {
    showToast(tx("بعض الصفوف بها أخطاء", "Some rows have errors"), "error", "review-check");
  } else if (warningCount > 0) {
    showToast(tx("البيانات صحيحة، لكن راجع تكلفة الشراء المظللة قبل الحفظ", "Rows are valid, but review the highlighted purchase cost before saving"), "error", "review-check");
  } else {
    showToast(tx("كل الصفوف صحيحة وجاهزة للحفظ", "All rows are valid and ready to save"), "success", "review-check");
  }
}

/** Asks the employee to confirm unusual purchase costs (stones or workmanship can explain them). */
function confirmCostWarnings(rowWarnings) {
  const count = Object.keys(rowWarnings).length;
  return window.confirm(tx(
    "تكلفة الشراء لـ " + count + " قطعة تختلف كثيرًا عن قيمة الذهب بسعر اليوم (التفاصيل تحت الصفوف).\nقد يكون هذا صحيحًا بسبب الأحجار أو المصنعية.\n\nهل تريد الحفظ كما هي؟",
    "The purchase cost of " + count + " item(s) is very different from the gold value at today's rate (details under the rows).\nThis can be correct because of stones or workmanship.\n\nSave them as entered?"
  ));
}

async function saveReviewRows() {
  if (reviewRequestRunning) return;
  const rows = getReviewRows();
  if (rows.length === 0) { showToast(errorMessage("EMPTY_BATCH"), "error", "review-check"); return; }
  if (rows.length > reviewConfig.max_rows) { showToast(errorMessage("TOO_MANY_ROWS"), "error", "review-check"); return; }
  const errors = {};
  rows.forEach((row, index) => {
    const fields = validateInventoryValues(row);
    if (Object.keys(fields).length) errors[index] = fields;
  });
  if (Object.keys(errors).length) {
    showRowMessages(errors, {});
    showToast(errorMessage("ROWS_HAVE_ERRORS"), "error", "review-check");
    return;
  }

  setReviewBusy(true);
  const key = registrationKeyFor(rows);
  let result = await postJson("/api/inventory/register-items.php", { rows: rows, idempotency_key: key });
  if (result.data.error === "COST_NEEDS_CONFIRMATION") {
    showRowMessages({}, result.data.row_warnings);
    if (!confirmCostWarnings(result.data.row_warnings)) {
      setReviewBusy(false);
      return;
    }
    result = await postJson("/api/inventory/register-items.php", { rows: rows, idempotency_key: key, confirm_cost_warnings: true });
  }

  if (result.ok) {
    clearRegistrationKey();
    // Keep the buttons disabled: the page is moving to the labels, and nothing must be saved twice
    const ids = result.data.items.map(function (item) { return item.id; });
    window.location.href = "/labels.php?new=1&ids=" + ids.join(",");
    return;
  }
  setReviewBusy(false);
  if (result.data.row_errors) showRowMessages(result.data.row_errors, {});
  showToast(errorMessage(result.data.error), "error", "review-check");
}

document.getElementById("review-add-row").addEventListener("click", function () { addReviewRow({}); });
checkButton.addEventListener("click", checkReviewRows);
saveButton.addEventListener("click", saveReviewRows);
document.addEventListener("languagechange", refreshReviewTable);
refreshReviewTable();
