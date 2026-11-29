# Customer display: integration with the sales page

The customer display (a read-only second screen for the customer) is connected to the real sales page
(`public/sales.php`). The cashier opens it from the sales page; it shows the cart while items are scanned and
a thank-you screen after a sale is saved. `public/dev-customer-display.php` (development only) still exists
to try the display without the sales workflow.

## Files

| File | Purpose |
|---|---|
| `src/customer_display.php` | Per-tab cashier contexts, display state, customer-facing fields, photos, revocation checks |
| `src/customer_display_sales.php` | The link with the team's sales workflow: shows the sales quote and the thank-you screen |
| `src/image_metadata.php` | Removes hidden metadata (EXIF, XMP, text) from photos sent to the display |
| `public/api/employee.php` | The sales API (team). `quote` and `checkout` also update the display of the tab that sent them |
| `public/api/customer-display/open.php` | Cashier tab: pair a display with THIS tab (returns token, context key and nonce once) |
| `public/api/customer-display/claim.php` | Cashier tab: on page load, keep this tab's display (the server rotates the tab nonce) |
| `public/api/customer-display/cancel.php` | Cashier tab: sale cancelled or cart emptied, show the welcome screen |
| `public/api/customer-display/close.php` | Cashier tab: end this tab's display only |
| `public/api/customer-display/heartbeat.php` | Cashier tab: "still here" every 10 s |
| `public/api/customer-display/publish.php` | Development harness only: prices item codes with `build_sale_quotation()` |
| `public/api/customer-display/state.php` | Display window: read-only state, by token |
| `public/api/customer-display/photo.php` | Display window: photo of an item it shows now, by its per-display ref, without metadata |
| `public/api/customer-display/pair.php` | Another device (iPad): exchanges the one-time pairing code from the QR link for its own display token |
| `public/assets/js/qr-code.js` | QR code generator made for this project (no external service or library) |
| `scripts/start-app-lan.cmd`, `scripts/lan-address.ps1` | Starts the server for the shop's Wi-Fi (customer display on another device) |
| `public/customer-display.php` + `assets/js/customer-display.js` | The display window (item cards and summary) |
| `public/assets/js/customer-display-cashier.js` | Cashier-side JavaScript (`CustomerDisplay`), used by the sales page and the invoice page |
| `database/migrations/006_customer_display_sessions.sql`, `007_customer_display_tab_contexts.sql`, `008_customer_display_device_pairing.sql` | The `customer_display_sessions` table, its per-tab context columns and the one-time pairing code |

## One price calculation

The display never prices anything and the browser never calculates prices.

1. The sales page asks for a quote (`operation: "quote"`) through `CustomerDisplay.request()`.
2. `employee_quote()` prices the cart once with `employee_build_quote()`, the same function checkout uses.
3. The same result goes to the cashier (in the answer) and to the tab's display (`publish_sales_quote_to_display()`).

**Exception (discount not approved):** an item's discount above the branch limit that the manager has not
approved (pending, rejected or not requested) is not shown to the customer: that item is priced by the same
function without its discount. After the manager approves, the next quote shows it on both screens.

## Per-item discounts (`employee_sales.php`, `pricing.php`)

- The request sends `line_discounts: [{item_id, discount_bhd, scan_id}]`. Each item has its OWN discount
  (`price_quote_line_discounts()`): nothing is spread over the cart or moved to another item. The tax rules are the
  same (`pricing_taxable()` / `pricing_vat()`, shared with `price_quote()`). An invoice-wide `discount_bhd` other
  than `"0"` is refused (`INVOICE_DISCOUNT_UNSUPPORTED`).
- The branch limit is checked per item (its discount against its own subtotal). Each line has a `line_key`: a hash of
  the item, its price inputs, its discount and its `scan_id`. A discount request (`discount_request` with `item_id`
  and `line_key`) is saved in `discount_approvals` for that ONE item. Checkout looks up, for every line above the
  limit, an approved request with exactly that line key, decided by a manager of the shop, and marks them all
  `used` (`sales.discount_approval_id` keeps the first one: the table has one column).
- `scan_id` is new each time the item is scanned. So a rescan resets the item's discount to zero, and an earlier
  request or approval, even one approved later ("late"), never applies after it.

## What the sales page does (`assets/js/employee-workflows.js`)

- **Open / close**: "فتح شاشة العميل / Open customer display" calls `CustomerDisplay.open()` directly in the click
  handler (pop-up blockers). A status label shows `open`, `closed`, `moved` or `duplicate`.
- **Every cart change** (scan, manual code, search result, remove, discount typed): the whole cart is priced again
  and shown. The discount is re-priced 0.6 s after typing stops. Requests are sent one at a time; a change made
  while a quote is running is priced right after it.
- **The current item** is the last one scanned. The discount field (with its code next to it) is that item's only.
  A **repeat scan** of an item already in the cart adds nothing and shows no notice: the item becomes the current
  item again (shown at once on the display), its discount goes back to 0 and it gets a new `scan_id`.
- **Staff messages** with meaning colours: green (applied, request sent, approved), amber (needs approval, waiting
  for the manager), red (rejected with the reason, errors). "Request sent" appears only after the server saved it,
  and is separate from the approval. While a request waits, the price and approval state are checked every 5 s.
  The request button cannot send twice; an answer for an item rescanned meanwhile is ignored.
- **Cart per tab** in `sessionStorage`, so a refreshed tab and its display stay identical. A cart saved by an older
  version (invoice discount, items without scan number) is loaded with no discount.
- **A price update that fails** (network, server refusal, wrong amount) never wipes the prices: the last valid
  answer stays on screen, marked "not updated" (muted rows, "(لم يُحدَّث)" after the total, red reason). Checkout,
  discount requests and approvals use only a quote that matches the cart as it is now.
- **Program updated while a page is open** (`src/app_version.php`): every page carries the version it was built with
  (`<meta name="app-version">`, and `?v=` on its scripts and stylesheets); every API answer carries the server's
  version (`X-App-Version`). When they differ, the page shows a bar asking to reload and refuses checkout until then;
  the customer display reloads itself. (Without this, a page opened before an update kept its old code and texts:
  it showed "already in cart", "invoice discount", and a generic error when the new server refused the old discount.)
- **Empty cart or "Cancel sale"**: `CustomerDisplay.cancel()`, the display shows the welcome screen.
- **Checkout** goes through `CustomerDisplay.request()` too. After the sale is saved and committed,
  `show_sale_thank_you_on_display()` shows the thank-you screen, then the welcome screen. If saving fails,
  nothing is sent and the quotation stays on the display.
- **Invoice page**: includes `customer-display-cashier.js` (for accounts that can sell) only to keep the tab's
  display connected after checkout. It changes nothing on the invoice.

The tab's context and nonce travel in the `X-Cashier-Context` / `X-Cashier-Nonce` headers and the update number in
`X-Display-Seq`. Because these are headers, the checkout body and its idempotency key are the same with or without
a display. A request without them simply has no display.

## What the customer sees

The display is for browsing and comparing: it shows the price of the item being looked at. Scanning sells nothing;
only the cashier's checkout button records a sale.

- One centred card: photo (or a small drawing when there is none), type, name, tag code, karat, weight, and the
  price labelled "سعر القطعة" with "شامل الضريبة والرسوم" below. With a valid discount: the original price crossed
  out, the discount, then the final price. A breakdown for this item only (gold value, workmanship, fees, discount,
  VAT) and, smaller, the gold price per gram for its karat.
- "قطع تمت معاينتها": the earlier items as small cards (name, karat, weight, current price), newest first.
- No cart total, no item count. One note "يُراجع السعر عند إتمام الشراء" and the time of the last price update.
- The main card fills the screen; its price is the largest element. Landscape: item information on one side, the
  price panel on the other. Portrait (iPad upright): name and photo, then the price, then the breakdown.
- "قطع تمت معاينتها" is a small muted strip at the bottom that scrolls sideways on its own; it never takes space
  from the main item. Arabic (RTL) and English (LTR); the page never scrolls and the price is never cut.

Only the fields in `quotation_for_customer()` reach the display. The item's tag code is shown. Not sent: item IDs, cost,
supplier, profit, the shop's own item-type IDs. Each line has a `ref` made with HMAC from the item and the
display's secret, which means nothing outside that display; the ref-to-item map is stored with the state and
never sent. Photos are served only for items of the quotation shown now, only with the display token (header),
without metadata (location, date, device), with `Cache-Control: no-store`.

## Customer display on another device (iPad on the same Wi-Fi)

The cashier works on the laptop; the iPad only shows the display. Nothing is opened on the router and no public
tunnel is used: the address works inside the shop's Wi-Fi only.

1. Start the app with `scripts\start-app-lan.cmd` (instead of `start-app.cmd`). It finds the laptop's Wi-Fi address,
   sets `MUSAGH_LAN_ORIGIN` (e.g. `http://192.168.1.20:8000`) and listens on the network as well. The cashier still
   uses `http://localhost:8000` on the laptop.
2. Sales page > **ربط جهاز آخر / Link another device**: shows a QR code (drawn in the browser by `qr-code.js`) and the
   same link to copy.
3. The iPad camera opens the link in Safari. The display page exchanges the code once (`pair.php`) and shows the welcome screen.
   The cashier's panel then says "device linked" and removes the QR code and the link.

Security:

- The QR link never contains the display token. It contains a **one-time pairing code** (16 random bytes, only its
  SHA-256 stored, in the URL fragment so it is never sent in a URL or log), valid **3 minutes**. Using it erases it, so a
  photo of the QR code is useless afterwards. An expired code shows "link expired" to the cashier.
- The iPad needs no sign-in and gets only its own display token (kept in that Safari tab's `sessionStorage`).
- Like a display window, the device display belongs to the **tab** that created the link: creating a new link or opening a
  display window in the same tab replaces it; other tabs are not affected.
- In network mode, other devices may open **only** the customer display page, its endpoints (`state`, `pair`, `photo`),
  its stylesheet, scripts and logo (`scripts/dev_router.php`). Sign-in, sales, manager and admin pages answer 403 to them.
- Traffic between the iPad and the laptop is plain HTTP inside the Wi-Fi (customer-facing prices and photos only).
  Use the shop's own password-protected Wi-Fi, never a guest or public network.

Windows Firewall (once, as administrator): set the shop Wi-Fi to **Private** (Settings > Network & internet > Wi-Fi >
the network > Network profile type: Private), then allow PHP on port 8000 for private networks and the local subnet only:

```powershell
New-NetFirewallRule -DisplayName "Musagh customer display (private Wi-Fi only)" -Direction Inbound -Action Allow `
  -Program "C:
mpp\php\php.exe" -Protocol TCP -LocalPort 8000 -Profile Private -RemoteAddress LocalSubnet
```

If Windows shows its own "allow access" window when the server starts, tick **Private networks** only. To remove the rule:
`Remove-NetFirewallRule -DisplayName "Musagh customer display (private Wi-Fi only)"`.

## Customer display on another device over the internet (hosted server, HTTPS)

When Musagh runs on a hosted server (see `deploy/README.md`), the cashier and the iPad both open the site's own address,
so no Wi-Fi mode is needed. The link origin is chosen by `display_link_origin()` (`src/customer_display.php`):

1. `MUSAGH_LAN_ORIGIN` (Wi-Fi mode, private addresses only) when it is set: a laptop in the shop, unchanged.
2. Otherwise config `app_url`, **only when it is `https://` on a real domain name** (`public_display_origin()`):
   plain `http`, `localhost`, `127.x`, a bare IP address, or an address with a path, query or user name are refused.
3. Otherwise `LAN_NOT_ENABLED` (a laptop run for itself only), as before.

The pairing is the same as on the Wi-Fi (one-time code in the URL fragment, 3 minutes, used once; the display token is
sent only in a header), and the whole link is encrypted by HTTPS. The display page calls `/api/customer-display/...`
with relative paths, so it works on any address. Tests: `tests/customer_display_origin_test.php` (every origin case).

## One independent display per cashier tab

Several cashiers may share one branch account, and several cashier tabs may share one browser (one PHP
session). So a display belongs to a **cashier context** issued by the server for **one tab**:

- **context key** and **tab nonce**: 32 random bytes each, returned once by `open.php`, kept by that tab in
  `sessionStorage` (survives a refresh) and sent with every cashier request. The server stores only their SHA-256 hashes.
- Every cashier request must match the context, the current nonce, the PHP session and the account.
  Another tab (another context) can never publish to, clear, complete or close this tab's display.
- Opening a display in a second tab creates a second context: it does **not** revoke or overwrite the first.

**Refresh**: the tab keeps its context; on load it calls `claim.php`, which rotates the nonce, and the page
re-publishes its current cart.

**Duplicated tabs** ("Duplicate tab" copies `sessionStorage`), handled in two layers:

1. In the browser: the loading tab asks the other tabs (BroadcastChannel) whether one of them uses the copied
   context. If so, it drops the context and starts **without a display** (status `duplicate`); it can open its own.
2. On the server: if two tabs ever hold the same context anyway, only the most recently loaded one works
   (its `claim` rotates the nonce). The other gets `CONTEXT_MOVED` and stops (status `moved`).

## Rules already enforced by the server

- Pairing is per cashier **tab context** (plus the sign-in session and account), never per branch or branch account.
- The display must belong to the cashier's branch; a quote or sale of another branch never reaches it.
- At most 10 open displays per sign-in session (`TOO_MANY_DISPLAYS`).
- Display token: 32 random bytes, only its SHA-256 hash stored, 12-hour expiry, sent in the URL **fragment** and
  then in the `X-Display-Token` header (never in a URL, log or Referer).
- Every display request re-checks: token, expiry, revocation, the cashier's account, shop status, branch,
  and the `sell` permission. Any failure revokes the display.
- Logout, session expiry or losing access revokes the displays of **all tabs** of that session.
- Updates older than the last applied one are ignored; the display ignores older versions.
- No heartbeat for 45 s: the display shows "not connected" and no prices (and no photos).

## Development harness

`/dev-customer-display.php` exists only when the server is started with `MUSAGH_DEV_TOOLS=1`
(`scripts/start-app-dev.cmd`). Its "Simulate completed sale" saves nothing. Never set the variable on a shared
or production server. It prices with `build_sale_quotation()`, which refuses discounts above the branch limit.
