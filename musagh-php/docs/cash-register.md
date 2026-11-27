# Cash register: opening, closing, manager review and closing reports

A branch opens its cash register at the start of a shift, records sales, refunds and cash movements in it, counts the
drawer at the end and submits the closing. The shop manager reviews every closing (approve, or return it for a new
count), monitors open registers and differences, and reads closing reports per shift, day, week or month.

The feature works with the existing **shared branch account** (one login per branch, used by every employee working in
it) and the existing **Sell** permission. It adds no individual employee accounts. A person may type their name when
opening or counting; it is saved as typed and always shown as **not verified**.

## Files

| File | Purpose |
|---|---|
| `database/migrations/015_cash_register.sql` | Tables `cash_register_sessions`, `cash_register_movements`, `cash_register_closings`; one open session per branch; `sales.register_session_id`, `return_requests.register_session_id`; `shop_settings.require_open_register` (default off) |
| `database/migrations/016_cash_register_review.sql` | Notification kinds `register_closing`, `register_discrepancy`, `register_returned`, `register_overnight`; database triggers that protect closings and sessions |
| `database/rollbacks/015_cash_register.sql`, `016_cash_register_review.sql` | Undo, in reverse order (016 first) |
| `src/cash_register.php` | Branch side: status, open, cash in / out, close; the session summary (expected cash); the setting |
| `src/cash_register_review.php` | Manager side: approve / return, notifications, overnight and unresolved monitoring, overview, filtered list |
| `src/cash_register_reports.php` | Closing reports: grouping, totals, per-branch rows, tables shared by the page, CSV and PDF |
| `src/views/register_views.php` | Shared rendering: figures, closing statement, counts and review history, badges |
| `public/register.php` + `assets/js/register.js` | Branch page: open, live summary, cash in / out, close with optional note and coin counting, statement, history, correction |
| `public/register-review.php` + `assets/js/register-review.js` | Manager page: overview, filters, sessions, statement with transactions, review form |
| `public/register-reports.php`, `public/register-reports-export.php` | Manager closing reports and their CSV |
| `public/report-pdf.php?report=registers` | Closing report as a real PDF (`src/report_documents.php` → `register_report_document`) |
| `public/api/employee.php` | Branch operations `register_status`, `register_open`, `register_movement`, `register_close` |
| `public/api/register/review.php` | Manager decision (approve / return) |
| `public/api/register/setting.php` + `assets/js/register-setting.js` | Settings → Cash register → "Require an open register to sell" |
| `src/employee_sales.php`, `src/employee_stock.php` | A sale / refund joins the branch's open session (or is refused when the setting is on and none is open) |
| `src/notifications.php`, `public/api/notifications.php`, `assets/js/notifications.js` | Register notifications, the menu badge and the monitoring sweep |
| `tests/cash_register_test.php`, `cash_register_review_test.php`, `cash_register_reports_test.php`, `cash_register_fixtures.php` | Tests and the isolated fixtures they use |

## States

```
open ──close──▶ closed (count 1, waiting) ──approve──▶ approved (final)
                    │
                    └──return──▶ returned ──new count──▶ closed (count 2, waiting) ──approve / return──▶ …
```

- **One open session per branch** at a time (unique index). Several shifts a day are allowed, one after another.
- A session belongs to the **business day it was opened** (Bahrain time), even if it is closed after midnight.
- A closed or returned session is **never reopened for sales**. Returning asks the branch for a new count of the same
  shift; it does not change any sale, refund or movement.
- Each count is a **revision** (`cash_register_closings.revision` 1, 2, …). `current_closing_id` points to the latest one.

## Calculations (integer fils)

```
Expected cash = Opening cash + Cash sales + Cash in − Cash refunds − Cash out
Difference    = Counted cash − Expected cash        (0: balanced, < 0: shortage, > 0: surplus)
Net sales     = Invoice totals of every payment method (VAT included, after discounts) − refunds of every method
```

- Card and bank transfer sales and refunds are shown apart and **never** enter the cash.
- A cash movement needs an amount above 0 and a **reason**; cash out cannot exceed the cash in the drawer.
- A closing with a difference needs a **note**. Counting by notes and coins is optional (BHD 20, 10, 5, 1, 0.5 and
  100, 50, 25, 10, 5 fils); the total fills the counted cash.
- When a sale or refund happens while the closing screen is open, the closing is refused with `REGISTER_CHANGED` and
  the screen shows the new figures (a hash of the figures and the last ids is compared).
- The closing saves a **snapshot** of every figure. Reports and statements read the snapshot of the latest count, never
  live data, so a later change elsewhere cannot alter a closed shift.

## Locking and concurrency

- Sales and refunds lock the branch's open session `FOR SHARE`; cash movements and the closing lock it `FOR UPDATE`.
  A closing therefore waits for a sale in progress and then sees it.
- Every branch operation uses the existing idempotency key and runs in one transaction (`employee_mutation`).
- The manager's decision locks the session `FOR UPDATE`, then the closing. Two managers deciding at the same moment:
  one wins, the other gets `REGISTER_ALREADY_REVIEWED` (or `REGISTER_STALE_CLOSING` when a newer count exists).

## Manager review

- **Approve**: allowed without a note when balanced; a closing with a difference needs a **justification**.
- **Return for correction**: needs a **reason**; the branch is notified and sees the reason on its register page.
- Managers cannot edit counted cash or any figure. The database enforces it too (migration 016):
  a closing's count and figures can never change; a reviewed closing cannot change at all; an approved session stays
  approved; a session cannot go back to `open`; opening cash and opening details cannot change.
- Every action is in the activity log: `register_opened`, `register_cash_in`, `register_cash_out`, `register_closed`,
  `register_approved`, `register_returned`, and `settings_changed` for the setting. Decisions are logged under the
  manager with the session's branch.

## Notifications (one per event, no duplicates)

| Event | To | Kind | Dedupe key |
|---|---|---|---|
| A closing is submitted (balanced) | Shop managers | `register_closing` | `register_closing:<closing id>` |
| A closing with a shortage or surplus | Shop managers | `register_discrepancy` | `register_closing:<closing id>` |
| A closing is returned | The branch account | `register_returned` | `register_returned:<closing id>` |
| A register still open after its business day | Managers and the branch | `register_overnight` | `register_overnight:<session id>` |
| A difference still not resolved after 24 hours | Shop managers | `register_discrepancy` | `register_unresolved:<closing id>` |

The overnight / unresolved checks run when a manager loads the registers page or the notifications (at most once every
5 minutes per manager login; the dedupe keys stop repeats across managers and logins). "Unresolved" means the latest
count has a difference and is still waiting for review 24 hours after it was submitted. The menu item "Cash registers" shows a badge with the closings waiting for review plus the
registers open past their day.

## Closing reports

- **Views**: per shift, daily, weekly (weeks start on Sunday), monthly. **Periods**: today, this week, this month, last
  month, this year, custom range (business days). **Branch**: the top-bar scope (one branch or all).
- **Included**: sessions of the period that were closed at least once (closed, returned or approved), each **once**,
  from its latest count. Open registers are listed apart and are not in the totals. Sales recorded with no session
  (setting off and no register open) are counted apart and pointed to the sales report.
- **Never added up**: opening, expected and counted cash are balances of one shift (the cash left in the drawer is the
  next shift's opening). They appear per shift only; grouped rows show cash movements, shortages and surpluses.
- **Three separate figures**: net cash (drawer movement), net sales (all methods, after refunds), gross sales profit
  (same definition as `src/sales_profit.php`, only for accounts allowed to see purchase costs).
- **Output**: CSV per table (UTF-8 with BOM, text that Excel could run as a formula written as text), a real PDF with
  key figures, the main table, the per-branch table and the shift details, and a print layout.

## Permissions

| Action | Who |
|---|---|
| Open, cash in / out, close, correct a returned count | Branch account with **Sell** |
| Review, monitor, closing reports, CSV, PDF | Shop manager (`register_review`) |
| Gross profit in the reports | Shop manager (`view_cost`) |
| "Require an open register to sell" | Shop manager (`settings`) |

Every query is limited to the account's shop; a branch account only sees its own branch.

## Deployment

1. Back up the database.
2. Apply `database/migrations/015_cash_register.sql`, then `016_cash_register_review.sql`.
   016 replaces `notifications_kind_check` with the four existing kinds plus the four register kinds.
3. The feature switches itself on when the tables exist (`register_schema_ready()`); before that the pages say the
   registers are not available, and selling works as before.
4. "Require an open register to sell" is **off** for every shop until a manager turns it on in Settings.

Rollback: `database/rollbacks/016_cash_register_review.sql`, then `015_cash_register.sql` (removes the register data).

## Tests

Run against an isolated test database only (the fixtures refuse a database whose name does not contain `test`).
Each run creates its own shop, branches, accounts and fresh items and removes them at the end, so runs never depend on
stock sold or registers left by an earlier run.

```
C:\xampp\php\php.exe musagh-php/tests/cash_register_test.php
C:\xampp\php\php.exe musagh-php/tests/cash_register_review_test.php
C:\xampp\php\php.exe musagh-php/tests/cash_register_reports_test.php
```

`tests/cash_register_fixtures.php create <out.json> [items]` / `clean <in.json>` gives browser tests the same isolated
fixture (the JSON holds the test password: keep it in a private temp file).
