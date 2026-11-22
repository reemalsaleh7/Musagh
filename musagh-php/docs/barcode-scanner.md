# Barcode scanner on every cashier page

For every signed-in account with the **sell** permission, a USB / Bluetooth barcode scanner works on every page of
the app (sales, inventory, invoices, gold prices, …), without clicking the barcode field first.
It is not active on the customer display.

| File | Purpose |
|---|---|
| `public/assets/js/scanner.js` | Tells a scan from typing, keeps this tab's scan queue. Printed **inline in `<head>`** by `src/views/app_shell.php` so it listens from the first moment of every page |
| `public/assets/js/employee-workflows.js` | Sales page: processes the queue (one item at a time, in order), cart selection, remove selected, empty cart |
| `src/views/app_shell.php` | Adds `scanner.js` and `customer-display-cashier.js` to every page of a seller (the customer display stays connected on every page) |

## How a scan is recognised

- At least 4 characters, each within **35 ms** of the previous one (a person types much slower).
- Handled **at once** when the scanner's Enter or Tab arrives. A scanner without an end key: **80 ms** after its last character.
- Its characters are taken back out of any field they reached; its Enter / Tab is stopped, so it never submits a form
  or records a sale. Normal typing and manual search (Arabic and English) are not affected.
- Arabic keyboard: the code is read from the physical keys (US layout), so `MS-1001` is read correctly even when the
  keys type Arabic letters.

## What happens with the code

- Every code (scanner, typed code, search result) joins this tab's queue in `sessionStorage`.
- On the sales page the item is added to the current cart; the server checks branch, permission and availability,
  the cart refuses duplicates, then the price and the customer display are updated.
- On any other page the same tab opens the sales page, which adds the item once and keeps the existing cart.
- A code leaves the queue only after the cart is saved, so nothing is lost while a page changes or the server answers.

## Settings per computer (no code change)

In the browser console of that computer:

```js
localStorage.setItem("musagh.scanner.settings", JSON.stringify({ maxGapMs: 60, idleEndMs: 120, openDelayMs: 400 }))
```

- `maxGapMs` (35): longest pause between two characters of one scan; raise it for a slow Bluetooth scanner.
- `idleEndMs` (80): end of a scan for scanners that send no Enter / Tab.
- `minLength` (4), `suffixGapMs` (150): shortest code; how late the scanner's Enter / Tab may come.
- `openDelayMs` (0): on other pages, wait this long after the last scan before opening sales. During the page change
  itself (about 0.1–0.2 s) the browser delivers keys to no page; a shop scanning several items very fast on other
  pages can set e.g. 400.

## Cart tools (sales page)

Tick items (or "select all"), then **إزالة المحدد / Remove selected**. **إفراغ السلة / Empty cart** asks for confirmation.
Both re-price the cart on the server and update the customer display (an empty cart shows the welcome screen).
