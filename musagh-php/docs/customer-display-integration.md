# Customer display: integration with the sales page

The customer display (a read-only second screen for the customer) is implemented as a reusable module.
The sales page (`public/sales.php`) is **not built yet**, so the display is **not connected to real sales**.
This document lists exactly what the sales page must call. Until then, `public/dev-customer-display.php`
(development only) shows the flow without saving any sale.

## Files

| File | Purpose |
|---|---|
| `src/customer_display.php` | Per-tab cashier contexts, server-side quotation, display state, revocation checks |
| `public/api/customer-display/open.php` | Cashier tab: pair a display with THIS tab (returns token, context key and nonce once) |
| `public/api/customer-display/claim.php` | Cashier tab: on page load, keep this tab's display (the server rotates the tab nonce) |
| `public/api/customer-display/publish.php` | Cashier tab: price the cart on the server and show it on this tab's display |
| `public/api/customer-display/cancel.php` | Cashier tab: sale cancelled, show the welcome screen |
| `public/api/customer-display/close.php` | Cashier tab: end this tab's display only |
| `public/api/customer-display/heartbeat.php` | Cashier tab: "still here" every 10 s |
| `public/api/customer-display/state.php` | Display window: read-only state, by token |
| `public/customer-display.php` + `assets/js/customer-display.js` | The display window |
| `public/assets/js/customer-display-cashier.js` | Cashier-side JavaScript (`CustomerDisplay`) to include in the sales page |
| `database/migrations/006_customer_display_sessions.sql`, `007_customer_display_tab_contexts.sql` | The `customer_display_sessions` table and its per-tab context columns |

## One independent display per cashier tab

Several cashiers may share one branch account, and several cashier tabs may share one browser (one PHP
session). So a display belongs to a **cashier context** issued by the server for **one tab**:

- **context key** and **tab nonce**: 32 random bytes each, returned once by `open.php`, kept by that tab in
  `sessionStorage` (survives a refresh) and sent with every cashier request in the `X-Cashier-Context` and
  `X-Cashier-Nonce` headers. The server stores only their SHA-256 hashes.
- Every cashier request must match the context, the current nonce, the PHP session and the account.
  Another tab (another context) can never publish to, clear, complete or close this tab's display.
- Opening a display in a second tab creates a second context: it does **not** revoke or overwrite the first.
- Reopening from the same tab replaces only that tab's display.

**Refresh**: the tab keeps its context; on load it calls `claim.php`, which rotates the nonce, and the page
re-publishes its current cart (the harness keeps its cart in `sessionStorage` for this).

**Duplicated tabs** ("Duplicate tab" copies `sessionStorage`), handled in two layers:

1. In the browser: the loading tab asks the other tabs (BroadcastChannel) whether one of them uses the copied
   context. If so, it drops the context and starts **without a display** (status `duplicate`); it can open its own.
2. On the server: if two tabs ever hold the same context anyway, only the most recently loaded one works
   (its `claim` rotates the nonce). The other gets `CONTEXT_MOVED` and stops (status `moved`). A copy holding
   an outdated nonce cannot claim the context or take it over with `open.php` (`CONTEXT_IN_USE`).

Two tabs therefore never silently share one display or mix carts.

## What the sales page must do

1. **Include the script** after `api.js`: `/assets/js/customer-display-cashier.js`, and register
   `CustomerDisplay.listen(fn)` to show the status (`open`, `closed`, `moved`, `duplicate`).
2. **Button** "فتح شاشة العميل / Open customer display": call `CustomerDisplay.open()` **directly in the click
   handler** (pop-up blockers). When the status becomes `open` (also after a refresh), call
   `CustomerDisplay.publish(currentCodes, discountBhd)` so the window gets the complete current cart.
3. **Every cart change** (item scanned, added or removed, discount changed): call
   `CustomerDisplay.publish(allCodesInCart, discountBhd)`. Always send the **whole** cart, not the change.
   Use the returned `data.quotation` to show the cashier's own totals: it is exactly what the customer sees.
   Answers marked `stale: true` must be ignored (a newer change was sent meanwhile).
4. **Keep the cart per tab** (e.g. in `sessionStorage`), so a refreshed tab and its display stay identical.
5. **Pricing**: when the sales page prices a cart itself (e.g. at checkout), use
   `build_sale_quotation($account, $branch_id, $codes, $discount_fils)`. It reuses `karat_rate_from_24k`,
   `price_item_line` and `price_quote`, and checks shop, branch, availability, rate freshness and the branch
   discount limit. Do not write another formula.
6. **Cancel sale**: call `CustomerDisplay.cancel()`.
7. **Complete sale** (the real checkout endpoint):
   - the browser sends the checkout with `CustomerDisplay.post(url, { ..., display_seq: CustomerDisplay.nextSeq() })`,
     so the request carries THIS tab's context headers;
   - **after the sale is saved and the transaction is committed**, the endpoint finds the tab's display with
     `find_cashier_display_for_request($account)` and, if it has one, calls
     `show_customer_display_thank_you($found['display'], $display_seq)`;
   - if saving fails, do **not** call it: the quotation stays on the display.
8. **Discounts above the branch limit** return `DISCOUNT_NEEDS_APPROVAL`. The manager-approval flow belongs to
   the sales workflow; once approved, that workflow must decide how the approved discount is published
   (e.g. pass the approval into `build_sale_quotation`, which currently only allows discounts within the limit).
9. **Quantities**: every item is one unique piece (one barcode), so there is no quantity field.

## Rules already enforced by the server

- Pairing is per cashier **tab context** (plus the sign-in session and account), never per branch or branch account.
- At most 10 open displays per sign-in session (`TOO_MANY_DISPLAYS`).
- Display token: 32 random bytes, only its SHA-256 hash stored, 12-hour expiry, sent in the URL **fragment** and
  then in the `X-Display-Token` header (never in a URL, log or Referer).
- Context keys and nonces are never logged; only their hashes are stored.
- Every display request re-checks: token, expiry, revocation, the cashier's account, shop status, branch,
  and the `sell` permission. Any failure revokes the display.
- Logout, session expiry or losing access (`sign_out_current_session`) revokes the displays of **all tabs** of that session.
- Updates older than the last applied one are ignored; the display ignores older versions.
- No heartbeat for 45 s: the display shows "not connected" and no prices.
- Only the fields in `quotation_for_customer()` reach the display (no cost, supplier, profit or item IDs).

## Development harness

`/dev-customer-display.php` exists only when the server is started with `MUSAGH_DEV_TOOLS=1`.
Development tools are **opt-in**: the normal `scripts/start-app.cmd` does not enable them; use
`scripts/start-app-dev.cmd` for development testing. Its "Simulate completed sale" saves nothing. Never set the
variable on a shared or production server. Each harness tab is an independent cashier.
