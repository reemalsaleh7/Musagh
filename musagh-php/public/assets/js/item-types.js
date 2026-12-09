/*
 * Item types shared by Quick entry, Import and the edit page.
 *
 * Every type dropdown has the attribute data-type-select. When the employee chooses
 * "+ Add type", the Add type dialog opens. After saving, the new type is added to EVERY type
 * dropdown on the page and selected in the dropdown where it was chosen. Other values on the page
 * are not touched. Cancelling puts the dropdown back to its previous value.
 *
 *   itemTypes                 the shop's types (from the page), updated when a type is added
 *   createTypeSelect(value)   a new type dropdown (used by the review table rows)
 */

const ADD_TYPE_VALUE = "__add_type__";
const itemTypes = JSON.parse(document.getElementById("item-types-data").textContent);
const typeDialog = document.getElementById("item-type-dialog");   // Missing when the account cannot add types
let selectWaitingForNewType = null;   // The dropdown where "+ Add type" was chosen

/** Simplified spelling, so "Anklet " = "anklet" and "خلخـال" = "خلخال" (same idea as the PHP code). */
function simplifyTypeName(name) {
  return String(name).trim().toLowerCase().replace(/\s+/g, " ")
    .replace(/[ً-ٟـ]/g, "")
    .replace(/[أإآ]/g, "ا").replace(/ة/g, "ه").replace(/ى/g, "ي");
}

function isKnownTypeKey(key) {
  return itemTypes.some(function (type) { return type.key === key; });
}

function createOption(value, arabicText, englishText) {
  const option = document.createElement("option");
  option.value = value;
  option.dataset.ar = arabicText;
  option.dataset.en = englishText;
  option.textContent = tx(arabicText, englishText);
  return option;
}

function createTypeOption(type) {
  return createOption(type.key, type.name_ar, type.name_en);
}

/**
 * A type dropdown for a review table row. A value from a file that matches no type
 * (e.g. "watch") is kept as a marked choice, so the employee sees what the file said.
 */
function createTypeSelect(value) {
  const select = document.createElement("select");
  select.name = "type";
  select.className = "form-input form-input-small";
  select.dataset.typeSelect = "";
  select.appendChild(createOption("", "—", "—"));
  itemTypes.forEach(function (type) { select.appendChild(createTypeOption(type)); });
  if (value && !isKnownTypeKey(value)) {
    const unknown = createOption(value, value + " ⚠", value + " ⚠");
    unknown.dataset.unknownType = "";
    select.appendChild(unknown);
  }
  if (typeDialog) select.appendChild(createOption(ADD_TYPE_VALUE, "+ إضافة نوع", "+ Add type"));
  select.value = value || "";
  return select;
}

/** Adds the new type to every type dropdown on the page, just before "+ Add type". */
function addTypeToAllSelects(type) {
  document.querySelectorAll("select[data-type-select]").forEach(function (select) {
    const addChoice = select.querySelector("option[value='" + ADD_TYPE_VALUE + "']");
    select.insertBefore(createTypeOption(type), addChoice);
  });
}

/** Rows read from a file with the new type's name (shown as "watch ⚠") now select the new type. */
function selectNewTypeWhereNameMatches(type) {
  const names = [simplifyTypeName(type.name_ar), simplifyTypeName(type.name_en)];
  document.querySelectorAll("select[data-type-select] option[data-unknown-type]").forEach(function (option) {
    if (!names.includes(simplifyTypeName(option.value))) return;
    const select = option.parentElement;
    const wasSelected = select.value === option.value;
    option.remove();
    if (wasSelected) select.value = type.key;
  });
}

/* ---------- The Add type dialog ---------- */

function openAddTypeDialog(select) {
  selectWaitingForNewType = select;
  const form = document.getElementById("item-type-form");
  form.reset();
  // Coming from a file value such as "anklet": put it in the matching language field
  const previous = select.dataset.previousValue || "";
  if (previous && !isKnownTypeKey(previous)) {
    form.elements[/[؀-ۿ]/.test(previous) ? "name_ar" : "name_en"].value = previous;
  }
  openDialog("item-type-dialog");
  form.elements.name_ar.focus();
}

/** Cancelled (Cancel, ×, or Escape): the dropdown goes back to what it was. */
function restoreWaitingSelect() {
  if (selectWaitingForNewType && selectWaitingForNewType.value === ADD_TYPE_VALUE) {
    selectWaitingForNewType.value = selectWaitingForNewType.dataset.previousValue || "";
  }
  selectWaitingForNewType = null;
}

async function saveNewType(event) {
  event.preventDefault();
  const form = event.target;
  const button = form.querySelector("[type='submit']");
  if (button.disabled) return;   // Already saving (double click)
  button.disabled = true;
  const result = await postJson("/api/inventory/add-item-type.php", readForm(form));
  button.disabled = false;

  if (!result.ok) {
    if (result.data.fields) showFieldErrors(form, result.data.fields);
    // A duplicate name: say which existing type it matches (e.g. "Rings" is the built-in "Ring")
    Object.entries(result.data.conflicts || {}).forEach(function ([field, type]) {
      const input = form.elements[field];
      const box = input && input.closest(".form-field") ? input.closest(".form-field").querySelector(".field-error") : null;
      if (box) box.textContent += " " + tx("(النوع الموجود: " + type.name_ar + ")", "(existing type: " + type.name_en + ")");
    });
    showToast(errorMessage(result.data.error), "error", "item-type");
    return;
  }

  const type = result.data.type;
  itemTypes.push(type);
  addTypeToAllSelects(type);
  selectNewTypeWhereNameMatches(type);
  const select = selectWaitingForNewType;
  if (select) {
    select.value = type.key;
    select.dataset.previousValue = type.key;
    select.dispatchEvent(new Event("change", { bubbles: true }));
  }
  selectWaitingForNewType = null;
  typeDialog.close();
  showToast(tx("تمت إضافة النوع: " + type.name_ar, "Type added: " + type.name_en), "success", "item-type");
}

/* ---------- Watching every type dropdown (also rows added later) ---------- */

// Remember the value before a change, so Cancel can put it back
document.addEventListener("focusin", function (event) {
  const select = event.target;
  if (select.matches && select.matches("select[data-type-select]") && select.value !== ADD_TYPE_VALUE) {
    select.dataset.previousValue = select.value;
  }
});

document.addEventListener("change", function (event) {
  const select = event.target;
  if (!select.matches || !select.matches("select[data-type-select]")) return;
  if (select.value === ADD_TYPE_VALUE) {
    if (typeDialog) openAddTypeDialog(select);
  } else {
    select.dataset.previousValue = select.value;
  }
});

if (typeDialog) {
  document.getElementById("item-type-form").addEventListener("submit", saveNewType);
  typeDialog.addEventListener("close", restoreWaitingSelect);
}
