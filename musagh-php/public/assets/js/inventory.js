/*
 * Inventory list.
 *
 *  1. Filters: changing the type, karat, status or branch updates the results straight away.
 *     Typed searches wait a moment (TYPING_DELAY_MS) so we do not search on every letter.
 *     Only the results are reloaded (inventory.php?...&partial=1), never the whole page.
 *     If an older request answers after a newer one, the older answer is ignored.
 *  2. Barcode scanner: the scanner "types" the code and then presses Enter.
 *     - Barcodes (MS-10001) are searched ONLY when Enter arrives, never after a pause,
 *       so a slow scanner never searches half a code.
 *     - After the results appear, the search text is selected, so the next scan replaces it.
 *     - A scan that starts while nothing is being edited goes into the search field automatically.
 *       Scans are NOT captured while the employee types in another field or a dialog is open.
 *  3. "Clear filters" empties the search, sets every dropdown to All and reloads the results.
 *  4. Choose items with the checkboxes, then print their barcode labels together.
 */

const filterForm = document.getElementById("inventory-filters");
const searchInput = document.getElementById("filter-q");
const resultsArea = document.getElementById("inventory-results");
const TYPING_DELAY_MS = 350;
// Text that is (or could still become) an item barcode: "M", "MS", "MS-", "MS-100", "MS-10001"
const BARCODE_PATTERN = /^m(s-?\d*)?$/i;

let typingTimer = null;
let latestRequestNumber = 0;       // Each load gets a number; only the newest one may show its results
let searchTextIsLastScan = false;  // True after an Enter search: the next scan replaces the text

/* ---------- Loading the results ---------- */

/** The filter values as a query string, without empty values (e.g. "q=MS-10001&karat=21"). */
function buildFilterQuery(page) {
  const params = new URLSearchParams();
  new FormData(filterForm).forEach(function (value, name) {
    if (String(value).trim() !== "") params.set(name, String(value).trim());
  });
  if (page > 1) params.set("page", page);
  return params.toString();
}

/**
 * Loads the results for the current filters.
 * options.page: page number; options.selectSearch: focus the search field and select its text afterwards.
 */
async function loadResults(options) {
  clearTimeout(typingTimer);
  const requestNumber = ++latestRequestNumber;
  const query = buildFilterQuery(options.page || 1);
  resultsArea.setAttribute("aria-busy", "true");

  let html;
  try {
    const response = await fetch("/inventory.php?" + (query ? query + "&" : "") + "partial=1", { credentials: "same-origin" });
    if (response.redirected) {   // Signed out in the meantime: the server sent the sign-in page
      window.location.reload();
      return;
    }
    if (!response.ok) throw new Error("HTTP " + response.status);
    html = await response.text();
  } catch {
    if (requestNumber === latestRequestNumber) {
      resultsArea.removeAttribute("aria-busy");
      showToast(errorMessage("NETWORK"), "error", "inventory-load");
    }
    return;
  }

  if (requestNumber !== latestRequestNumber) return;   // A newer search was started: ignore this older answer

  resultsArea.innerHTML = html;
  resultsArea.removeAttribute("aria-busy");
  history.replaceState(null, "", "/inventory.php" + (query ? "?" + query : ""));   // Refresh keeps the filters
  announceItemCount();
  updateSelectionBar();
  if (options.selectSearch) {
    searchInput.focus();
    searchInput.select();
  }
}

/** Tells screen reader users how many items were found. */
function announceItemCount() {
  const total = document.getElementById("inventory-total");
  const count = total ? total.textContent : "0";
  document.getElementById("inventory-status").textContent = tx("عدد القطع: " + count, "Items: " + count);
}

/* ---------- Search field and barcode scanner ---------- */

/** A key that types one visible character (not Shift, Enter, arrows... and not Space). */
function isCharacterKey(event) {
  return event.key.length === 1 && event.key !== " " && !event.ctrlKey && !event.altKey && !event.metaKey;
}

searchInput.addEventListener("keydown", function (event) {
  if (event.key === "Enter") {
    // End of a scan (or the employee pressed Enter): search now with the complete text
    event.preventDefault();
    searchTextIsLastScan = true;
    loadResults({ selectSearch: true });
  } else if (isCharacterKey(event)) {
    // First character of a new scan: replace the previous barcode, even if it is not selected
    if (searchTextIsLastScan) searchInput.value = "";
    searchTextIsLastScan = false;
  } else if (event.key === "Backspace" || event.key === "Delete") {
    searchTextIsLastScan = false;   // The employee is correcting the text by hand
  }
});

searchInput.addEventListener("input", function () {
  clearTimeout(typingTimer);
  // Barcodes wait for Enter (a slow scanner pauses between characters). Other text waits for a short pause.
  if (BARCODE_PATTERN.test(searchInput.value.trim())) return;
  typingTimer = setTimeout(function () { loadResults({}); }, TYPING_DELAY_MS);
});

/** True when a key press must NOT be taken as a scan: typing in another field, or a dialog is open. */
function isTypingElsewhere(target) {
  if (document.querySelector("dialog[open]")) return true;
  if (target === searchInput) return true;   // Already typing in the search field
  if (target.closest && target.closest("#inventory-filters select")) return false;   // Filter dropdowns are not "editing"
  if (target.tagName === "INPUT") return !["checkbox", "radio", "button", "submit"].includes(target.type);
  return target.tagName === "TEXTAREA" || target.tagName === "SELECT" || target.isContentEditable;
}

// A scan that starts when the focus is elsewhere on the page (e.g. after clicking a checkbox or a filter)
document.addEventListener("keydown", function (event) {
  if (!isCharacterKey(event) || isTypingElsewhere(event.target)) return;
  event.preventDefault();
  searchInput.focus();
  searchInput.value = event.key;   // Starts a new search text, replacing the previous barcode
  searchTextIsLastScan = false;
  searchInput.dispatchEvent(new Event("input"));
});

/* ---------- Filters ---------- */

filterForm.querySelectorAll("select").forEach(function (select) {
  select.addEventListener("change", function () { loadResults({}); });
});

filterForm.addEventListener("submit", function (event) {
  event.preventDefault();
  loadResults({});
});

function clearFilters() {
  searchInput.value = "";
  searchTextIsLastScan = false;
  filterForm.querySelectorAll("select").forEach(function (select) { select.value = ""; });
  loadResults({ selectSearch: true });
}

document.getElementById("clear-filters").addEventListener("click", clearFilters);
document.getElementById("clear-filters").hidden = false;
document.getElementById("filter-submit").hidden = true;   // Results update by themselves

// Page links inside the results load the other page without reloading
resultsArea.addEventListener("click", function (event) {
  const link = event.target.closest("a[data-page]");
  if (!link) return;
  event.preventDefault();
  loadResults({ page: Number(link.dataset.page) });
});

/* ---------- Choosing items and printing labels ---------- */

function getItemCheckboxes() {
  return Array.from(resultsArea.querySelectorAll(".item-checkbox"));
}

function getSelectedItemIds() {
  return getItemCheckboxes().filter(function (box) { return box.checked; }).map(function (box) { return box.value; });
}

function updateSelectionBar() {
  const count = getSelectedItemIds().length;
  document.getElementById("selection-bar").hidden = count === 0;
  document.getElementById("selection-count").textContent = tx(count + " قطعة محددة", count + " selected");
}

// The checkboxes are replaced each time the results load, so listen on the results area
resultsArea.addEventListener("change", function (event) {
  if (event.target.id === "select-all-items") {
    getItemCheckboxes().forEach(function (box) { box.checked = event.target.checked; });
  }
  updateSelectionBar();
});

document.getElementById("print-selected-labels").addEventListener("click", function () {
  window.location.href = "/labels.php?ids=" + getSelectedItemIds().join(",");
});

document.addEventListener("languagechange", updateSelectionBar);
