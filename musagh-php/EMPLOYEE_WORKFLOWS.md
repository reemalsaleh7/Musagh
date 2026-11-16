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

Quotes take `item_ids` and `discount_bhd`. Checkout adds `quote_key`,
`payment_method`, optional `payment_reference` (required for card/bank transfer),
optional `customer_name`, and `approval_id` when above the branch discount limit.
Prices are recomputed server-side with current saved fresh rates/settings under item
locks. Changes require a new quote. Gold rates must first be configured/refreshed
through the existing gold-rate service. No external payment or refund is executed:
these workflows record the employee's completed payment/refund and reference.

Invoice data is snapshotted in existing `sales` and `sale_lines` tables. Invoice
numbers include shop ID and a transactional per-shop counter. Purchase costs are
not returned to employees. Printing/Save PDF uses the browser print dialog and
requires the existing print permission for the print route/button.

## Teammate approval integration (no approval UI supplied)

* Discount requests write existing `discount_approvals`: `pending`, requesting
  account, item IDs, subtotal/discount and a SHA-256 `quote_key`. A manager interface
  must set `approved` or `rejected`, `decided_by`, `decided_at`, and decision reason.
  `decided_by` must refer to a manager in the same shop. Checkout requires the exact
  current quote and requesting account and atomically consumes the approval as
  `used`. Changed rates, items, tax or discount limits invalidate the quote identity.
* Employee return requests write existing `return_requests` as `pending`. The
  manager interface must set `approved` or `rejected` and decision metadata, with
  a manager of the same shop. There is no client-side approval flag or employee
  approval API. One active/completed return is permitted per original sale line.
  Both manager decision interfaces must lock the request and transition only a
  still-`pending` row; they must never overwrite `used` or `refunded` states.
* The fixed 72-hour window applies at request submission. A timely request may be
  approved/refunded later. Refunds copy the original sale-line amount and payment
  method, ignoring current gold rates. Employees must confirm physical receipt,
  condition and availability: `good` returns become `available`; `damaged` and
  `needs_inspection` become `pending_inspection`. Manager inspection/release screens
  remain a teammate responsibility.
* Dispatch and receipt use existing `transfers` and item states. Only active same-shop
  destination branches can be selected. Only the destination can confirm receipt.
  Existing manager transfer-issue resolution screens are outside this implementation.
* Support creation/viewing is scoped to the shared account, branch and shop.
  Authorized replies/statuses recorded by platform support are displayed. Admin
  handling and screenshot attachments are not implemented by this employee scope.

## Verification

Database tests refuse to run without an explicit flag, exact loopback host/port,
`musagh` database, `musagh_app` session/effective role, and the known local PostgreSQL
18 process/data directory. They create marked fixtures, one temporary gold-rate
row, worker processes and a private temporary loopback HTTP server, then clean up.
The temporary rate exists only during tests; sequence advances remain. No gold
provider calls occur. Do not run these suites on production or an unknown database.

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
