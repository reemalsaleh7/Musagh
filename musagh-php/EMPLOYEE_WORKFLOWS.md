# Branch employee workflow contracts

The employee pages are `sales.php`, `invoices.php`, `invoice.php`, `transfers.php`,
`returns.php`, and `support.php`. Existing manager/admin placeholders and interfaces
are not implemented or replaced by this work. The original Senior Project DOCX is
not in this checkout; the return rules below were explicitly confirmed by the owner.

## Database setup

Migration `006_employee_operation_requests.sql` adds one retry ledger, used by
checkout, discount requests, dispatch, receipt, returns, refunds and support creation.
It is committed together with business records and audit events. Do not purge it
without a defined retry-retention policy: deleting keys removes replay protection.
On other development installations apply normal pending migrations before using
the employee workflows. No PostgreSQL upgrade or new provider service is required.

## API and retries

`POST /api/employee.php` requires a signed-in, active shared branch account, its
current capability, and `X-CSRF-Token`. It reloads permissions from PostgreSQL.
`operation` selects the function. Read operations are `scan`, `search`, `quote`, and
`support_detail`. Mutations additionally require `idempotency_key` (16–128 ASCII
letters/digits or `.`, `_`, `:`, `-`). A key is scoped to account and operation.
Identical retries return the committed response; different payloads return 409.
Failed transactions do not consume keys. Browser keys survive reloads when
sessionStorage is available; in-page retries also work when storage is blocked.

Quotes take `item_ids` and per-item `line_discounts` (item_id, discount_bhd, scan_id).
The legacy invoice-wide `discount_bhd` accepts zero only. Checkout adds `quote_key`,
`payment_method`, optional `payment_reference` (required for card/bank transfer),
optional `customer_name`. The server finds each above-limit line's exact manager approval;
an employee-supplied approval flag or ID never grants permission.
Prices are recomputed server-side with current saved fresh rates/settings under item
locks. Changes require a new quote. Gold rates must first be configured/refreshed
through the existing gold-rate service. No external payment or refund is executed:
these workflows record the employee's completed payment/refund and reference.

Invoice data is snapshotted in existing `sales` and `sale_lines` tables. Invoice
numbers include shop ID and a transactional per-shop counter. Purchase costs are
not returned to employees. Printing/Save PDF uses the browser print dialog and
requires the existing print permission for the print route/button.

## Integration with the current manager and administrator modules

* Discount requests write existing `discount_approvals`: `pending`, requesting
  account, item IDs, subtotal/discount and a SHA-256 `quote_key`. A manager interface
  in `approvals.php` sets `approved` or `rejected`, `decided_by`, `decided_at`, and decision reason.
  `decided_by` must refer to a manager in the same shop. Checkout requires the exact
  current quote and requesting account and atomically consumes the approval as
  `used`. Changed rates, items, tax or discount limits invalidate the quote identity.
* Employee return requests write existing `return_requests` as `pending`. The
  existing manager interface sets `approved` or `rejected` and decision metadata, with
  a manager of the same shop. There is no client-side approval flag or employee
  approval API. One active/completed return is permitted per original sale line.
  Both manager decision interfaces must lock the request and transition only a
  still-`pending` row; they must never overwrite `used` or `refunded` states.
* The fixed 72-hour window applies at request submission. A timely request may be
  approved/refunded later. Refunds copy the original sale-line amount and payment
  method, ignoring current gold rates. Employees must confirm physical receipt,
  condition and availability: `good` returns become `available`; `damaged` and
  `needs_inspection` become `pending_inspection`. Manager inspection/release screens
  are supplied by the existing manager approval module.
* Dispatch and receipt use existing `transfers` and item states. Only active same-shop
  destination branches can be selected. Only the destination can confirm receipt.
  The destination may submit `transfer_issue` with a reason (maximum 500 characters).
  This locks the transfer/item, sets `issue_reported` and records the reporter/time/reason.
  Stock remains In Transit at the source. Receipt is blocked while the issue awaits the
  existing manager resolution (`received` or `returned_to_source`).
* Support creation/viewing is scoped to the shared account, branch and shop.
  Authorized replies/statuses recorded by platform support are displayed. Admin
  `support_reply` adds a message of 1–2000 characters without changing status.
  Closed tickets accept no new replies or attachments. Screenshots use the existing
  `support_screenshots` table, a private upload endpoint and an authorized read endpoint;
  administrators can open them from their existing inbox. JPEG/PNG/WebP only, maximum
  3 MiB. Upload retry keys are bound to the actual file content. Ensure PHP's upload and
  POST size limits permit the documented file size. No new mail/notification policy is added.

## Inventory editing, archive and photo removal

Migration `010_inventory_archive.sql` adds only the `archived` item state. Apply it through
the existing migration runner after reviewing pending migrations. It is not applied to a
developer's existing database by the tests. A manual rollback is under `database/rollbacks/`;
it refuses to proceed while archived rows remain (restore those through the app first).

* Editing locks/reloads the account, shop, branch and item. It rechecks current scope,
  inventory permission and Available state. A branch edit always retains the locked row's
  current purchase cost, including a manager's newer value.
* Branch accounts with inventory permission may archive/restore their own branch's items.
  The item detail page offers a confirmation dialog. Only Available items without sale lines,
  return records, active transfers or pending/approved discounts may be archived. Completed
  transfer and audit history is retained. No item is hard-deleted, and item codes are never reused.
* Archived items remain accessible through the archive filter and detail/history page; they
  are excluded from normal inventory lists and Available-stock operations/totals. Restore
  rechecks permissions/dependencies and changes Archived to Available in the same branch.
* `photo_remove` commits the null path and audit entry together, then retires only an
  unreferenced file. Rollback retains the old photo; replay cannot remove a newer replacement.
* Custom types remain shared shop definitions. Creation now serializes duplicate/limit checks
  and auditing. No shared-type rename/delete policy or historical type rewrite is introduced.

## Verification

For this completion pass, use a separate disposable PostgreSQL 18 cluster under
`/tmp/musagh-m3-test.<random>/data`, a private Unix socket in its sibling `socket/`,
an app role `m3_test_app` and a database named `musagh_m3_test_<hex>` (never port 5433).
Place its configuration at the temporary root's `config.php`, with database connection
fields and `member3_test_data_dir`. The guard verifies config, process and live connection
identity before any fixture writes. Initialize the schema only in that disposable database.

With `MUSAGH_MEMBER3_TESTS=1` and `MUSAGH_CONFIG_FILE` pointing to that temporary config:

```
php musagh-php/tests/member3_completion_test.php
MUSAGH_PHOTO_TESTS=1 php musagh-php/tests/item_photo_replacement_test.php
MUSAGH_REGISTRATION_TESTS=1 php musagh-php/tests/inventory_registration_test.php
MUSAGH_HISTORY_TESTS=1 php musagh-php/tests/item_history_test.php
EMPLOYEE_TESTS=1 php musagh-php/tests/employee_workflows_test.php
node musagh-php/tests/member3_validation_ui_test.mjs
```

The completion suite starts/stops its own guarded HTTP server, tests live lock contention,
cross-role issue resolution, replies/attachments, rollback and data isolation, and cleans its
own fixture IDs/files. It never restores global settings or document counters.

The older opt-in mode of the four focused suites checks exact loopback host/port,
`musagh` database, `musagh_app` session/effective role, and the known local PostgreSQL
18 process/data directory. They create marked fixtures, one temporary gold-rate
row, worker processes and a private temporary loopback HTTP server, then clean up.
The temporary rate exists only during tests; sequence advances remain. No gold
provider calls occur. Do not use that older mode against an existing development database;
use the disposable override above. Do not run these suites on production or an unknown database.

```
EMPLOYEE_TESTS=1 php musagh-php/tests/employee_workflows_test.php --verify
EMPLOYEE_TESTS=1 php musagh-php/tests/employee_workflows_test.php
node musagh-php/tests/employee_workflows_ui_test.mjs
php musagh-php/tests/pricing_test.php
```

The database suite covers authorized lookup/pricing, VAT, discount allocation and
approval, snapshots, idempotency conflicts, double-selling, dispatch/receipt,
72-hour requests, original-price/condition handling, support isolation, rollback
fault injection, real concurrent connections, authenticated pages/API, CSRF and
stored-text escaping. Browser-script tests use a DOM test double, not a physical
scanner/printer or a full browser. Native printing and hardware remain manual checks.
