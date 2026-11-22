# Subscription plans, billing and access

Platform subscription billing for Musagh (the platform charging shops). It is separate from the shops' own jewellery
sales (`sales`, `sale_lines`, `invoice_counters` are not used). There is **no payment gateway and no automatic
charge**: renewals and payments are recorded manually by a platform administrator.

## Files

| File | Purpose |
|---|---|
| `database/migrations/009_subscription_billing.sql` | Plans and versions, period price fields, settings, invoices, payments, events, reminders |
| `src/subscription_billing.php` | All rules: plans, quotes, creation/renewal, invoices, payments, reversals/refunds, cancellation, access, limits, reminders, overview |
| `src/subscription_access.php` | One access rule for every shop page and API (called from `require_signed_in_page/api`) |
| `src/subscriptions.php` | Coverage of periods (unchanged rules) + month-end dates + `billing_schema_ready()` |
| `public/admin-renewals.php` | Administrator overview: cards, search, filters, sort, pagination, CSV export (`admin-subscriptions-export.php`) |
| `public/admin-subscription.php` + `assets/js/admin-subscription.js` | One shop: overview, invoices & payments, history, renew / cancel / suspend |
| `public/admin-plans.php` + `assets/js/admin-plans.js` | Plans and prices (versions, archive) |
| `public/admin-billing-settings.php` | Company details, subscription tax, payment terms, grace days, access policy, reminder days |
| `public/api/admin/subscription-billing.php` | The administrator's billing API (every operation, server-validated, CSRF) |
| `public/subscription.php` | Shop manager: read-only view of their own subscription, invoices, payments, reminders |
| `public/subscription-document.php` | Printable invoice / receipt / credit note (admin or the manager of that shop only) |
| `public/subscription-inactive.php` | Page for branch accounts while access is restricted |
| `scripts/subscription-reminders.php` | Daily job creating in-app reminders (no email/SMS) |

## Rules

- **Money** is whole fils (3 decimals), validated on the server. Tax: `round half up` of subtotal × rate.
- **Plans**: every edit saves a new version; a period keeps the version it was agreed with. Empty price or limit =
  *not configured* (shown as such, never 0). A plan without a price for the chosen cycle cannot be sold. Plans are
  archived, never deleted. Only the newest version can be chosen for a new period.
- **Older data** (before migration 009): periods keep plan and dates; price, cycle, tax and payments stay NULL and are
  shown as *unknown*. No invoice is created for them.
- **Dates** use the Bahrain date. A period of N months ends the day before the same day N months later; when that day
  does not exist (31 Jan, 29 Feb), it ends on the last day of the shorter month (31 Jan + 1 month → 28/29 Feb).
- **Coverage**: "current period end" vs "end of all consecutive coverage" (periods continuing without a gap). Gaps are
  not coverage. Early renewal starts the day after the consecutive coverage ends (remaining days kept); an ended
  subscription starts today by default. Overlaps are refused (also by a database constraint). Changing the plan at
  renewal is a scheduled change: today's plan and limits do not change; nothing is prorated.
- **Downgrade below usage** (active branches / active+invited accounts above the new plan's limits) is refused with the numbers.
- **Limits** are enforced on the server when a branch is created or turned on, and when a branch account is created or enabled
  (each in one transaction with the shop row locked, so parallel requests are checked one after the other).
- **Every period goes through the billing service**: shop registration (`register-shop`), the subscription page and the older
  renew endpoint (`api/admin/renew-subscription.php`, which now needs whole months / years and a priced plan). There is no period
  without a price, except an explicit **complimentary (free)** period: only a platform administrator, with the box ticked, a reason
  (5+ characters) and a confirmation; no invoice, kept with its reason in the history and the activity log (also checked by the database).
- **Plan modules** (`modules` on a plan version) are ENFORCED on the server: `reports`, `insights`, `transfers`, `customer_display`
  (pages, APIs and menu). *Not configured* (NULL) switches nothing off. Plan *features* are descriptive text only.
- **Suspension is administrative**: billing never writes the shop status; paying or renewing never lifts a suspension
  (the access state reports `kind` = administrative or billing).
- **Invoices** `SINV-YYYY-000001`, **receipts** `SRCT-…`, **credit notes** (reversal/refund) `SCRN-…`: numbered in a
  locked counter, with company and shop snapshots. Printable; "download" = browser Print → Save as PDF.
- **Payment status** is derived: paid / partial / unpaid / overdue (balance after the due date) / void, and per shop
  also *no invoice* or *unknown* (older period). Overpayment is refused (no credit balance). A posted payment is never
  edited or deleted: a *reversal* (mistake) or *refund* (money returned) is a linked row, never more than what is left.
- **Cancellation**: the effective date is the last covered day; later periods are voided (kept), the running one ends
  early (original end kept). It does not refund anything. An invoice without money on it can be voided with a reason.
- **Suspension / reactivation** (existing shop status) are also written to the subscription history with reason and date.
- **Idempotency and concurrency**: creation and payments carry a request key (same key = same result); every change
  runs in a transaction with the shop row locked.
- **History**: `subscription_events` (actor, time, reason, effective date, details) + the activity log.

## Access policy (`subscription_billing_settings.access_enforcement`)

| State | Meaning |
|---|---|
| `not_configured` (default) | Nothing is restricted; pages show warnings. **Owner decision pending.** |
| `warn_only` | Same, decided explicitly. |
| `restrict` | After coverage ends, or an invoice of a started period is overdue, **plus the grace days**: the manager can open only the subscription page, its documents and the account page (other pages redirect, other APIs answer 403 `SUBSCRIPTION_INACTIVE`); branch accounts see "subscription inactive". No data is deleted; renewal + payment restores access. |

Suspended or cancelled shops cannot sign in at all (unchanged existing rule).

## Setup

See **`docs/activation-checklist-009.md`** for the step-by-step activation (pending migrations, backup check, rollback).

1. Back up the database (below), then apply the migration: `C:\xampp\php\php.exe musagh-php\database\migrate.php`.
   Until it is applied, the app works as before and the billing pages answer "database update required".
2. Billing settings: company names (both languages), CR, VAT number, **subscription tax** (no tax or VAT %), payment
   terms, grace days, access policy, reminder days.
3. Plans & prices: set monthly/annual prices and limits for each plan (a new version is saved).
4. Per shop: Subscriptions → Details & renew → preview → confirm. Record payments when received.
5. Optional daily job (Task Scheduler): `C:\xampp\php\php.exe musagh-php\scripts\subscription-reminders.php`.

## Backup, migration and rollback

Backup (custom format, read-only on the database):

```
"C:\Program Files\PostgreSQL\17\bin\pg_dump.exe" -h 127.0.0.1 -p 5433 -U musagh_admin -d musagh -F c -f musagh-before-009.dump
```

Migration 009 only adds tables and columns, sets `plan_version_id` of existing periods to version 1 of their own plan,
replaces the fixed plan list by a foreign key to `subscription_plans`, widens the `source` list, and recreates the
overlap rule so that voided periods do not block new ones. It deletes nothing. It runs in one transaction and is safe
to run twice (`IF NOT EXISTS`, `ON CONFLICT`).

Rollback, preferred: restore the backup into a new database and switch to it
(`pg_restore -h 127.0.0.1 -p 5433 -U musagh_admin -d musagh_restored -C musagh-before-009.dump` after creating it).
Rollback in place (loses every plan, invoice, payment and event recorded since; old code required):

```sql
BEGIN;
DROP TABLE subscription_notices, subscription_events, subscription_payments, subscription_invoices,
           subscription_document_counters, subscription_billing_settings;
ALTER TABLE subscriptions DROP CONSTRAINT subscriptions_no_overlap;
-- Voided periods would count again after this step: review them first (SELECT * FROM subscriptions WHERE voided)
-- and decide what to do with them; nothing is deleted here.
ALTER TABLE subscriptions DROP CONSTRAINT subscriptions_complimentary_reason,
    DROP COLUMN is_complimentary, DROP COLUMN complimentary_reason;
ALTER TABLE subscriptions DROP CONSTRAINT subscriptions_plan_code_fkey,
    DROP COLUMN plan_version_id, DROP COLUMN billing_cycle, DROP COLUMN cycles, DROP COLUMN list_price_fils,
    DROP COLUMN discount_fils, DROP COLUMN discount_reason, DROP COLUMN agreed_price_fils, DROP COLUMN voided,
    DROP COLUMN original_end_date, DROP COLUMN cancelled_at, DROP COLUMN cancelled_by, DROP COLUMN cancel_reason;
ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_no_overlap
    EXCLUDE USING gist (shop_id WITH =, daterange(start_date, end_date, '[]') WITH &&);
DROP TABLE subscription_plan_versions, subscription_plans;
ALTER TABLE subscriptions DROP CONSTRAINT subscriptions_source_check;
ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_source_check CHECK (source IN ('registration', 'renewal'));
ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_plan_check CHECK (plan IN ('basic', 'professional', 'enterprise'));
DELETE FROM schema_migrations WHERE filename = '009_subscription_billing.sql';
COMMIT;
```

(The last two CHECKs fail if periods with new plan codes or `source = 'new'` exist: those must be decided first. Free periods
lose their "free" mark and reason, so export them first if needed. Periods ended early by a
cancellation keep their shortened end date; `original_end_date` is lost by this rollback, so copy it first if needed.)

## Decisions still for the owner

- Access policy (`not_configured` until chosen), grace days, payment terms.
- Subscription tax treatment (VAT registration and rate, or no tax) — the app does not assume one.
- Real plan prices and limits (none were invented).
- Which plan should switch off which modules (all *not configured* today).
- Credit balances (not implemented: overpayments are refused).
- Email/SMS reminders (none configured; reminders are in-app only).
- Whether to remove the older renew endpoint (it now goes through the billing service; no page uses it).
- Whether suspended shops' managers should see their billing page (today they cannot sign in, as before).

## Demo plans configured on 2026-11-21 (DEMO pricing, not final commercial prices)

| Plan | Monthly | Annual | Active branches | Modules on |
|---|---|---|---|---|
| Basic v2 "(demo pricing)" | 40.000 BHD | 450.000 BHD | 1 | reports, customer display |
| Professional v2 "(demo pricing)" | 90.000 BHD | 1000.000 BHD | 5 | reports, customer display, transfers, branch comparison |
| Enterprise | — | — | — | archived (existing agreements keep it) |

- **Account model**: one manager account per shop (checked when it is created) + one shared account per branch (unique
  index). No per-employee pricing: new versions have no user limit; plan comparisons show the branch limit.
- **Branch comparison** is the module `branch_comparison` (the "by branch" report sections and their CSV exports).
- **Insights** (AI assistant / forecasts) is not built: switched off in both plans and not advertised. "Advanced
  analytics" is not offered until such a feature exists.
- **Policy**: `restrict` with 7 grace days after the coverage end or an unpaid invoice's due date. Older periods keep
  version 1 (all modules on, price unknown).
- Real company identity, tax status, payment terms and bank details stay **not configured** (paid invoices are refused
  until set). The isolated demo database only uses "DEMO Billing Co - NOT FOR COMMERCIAL USE" with a TEST 10 % VAT.
