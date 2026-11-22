# Activation checklist: migration 009 (subscription billing)

> **Status 2026-11-21:** applied to the local app database (`127.0.0.1:5433/musagh`, used by `localhost:8000`).
> Backup before: `C:\Users\reema\AppData\Local\Musagh\backups\musagh-before-009-20261121-213142.dump` (restore verified into an isolated
> database). Existing rows unchanged; no price, tax, invoice or payment created. Remaining: the settings in section 4.

For the person who activates billing on the real database (PostgreSQL 17, port **5433**, database `musagh`).
Never use the PostgreSQL on port 5432. Run every command from the folder that holds `musagh-php`.

## 1. What `migrate.php` will run

`migrate.php` applies, in name order, every file in `database/migrations/` that is not in `schema_migrations`.
Each file runs in its own transaction.

State read on 2026-11-20 (read-only query): `002`–`008` are applied. **The only pending file is
`009_subscription_billing.sql`.** Check again just before activating; the result must list 009 only:

```sql
SELECT filename FROM schema_migrations ORDER BY filename;   -- expect 002 ... 008
```

If another file appears as pending, stop and review it first.

009 only adds: plans and versions (with enforced `modules`), period price fields, the `is_complimentary` and
`complimentary_reason` fields with their check, settings, invoices, payments, events and reminders. It changes three
rules on `subscriptions`:

- the plan list becomes a foreign key;
- `source` also allows `new`;
- the overlap rule ignores voided periods.

Schema changes vs data: 009 changes the **schema** (new tables, new columns, three replaced rules). On **existing data**
it only fills the new column `plan_version_id` (version 1 of each period's own plan) and the new columns' defaults; no
existing value is changed or deleted. It is safe to run twice. Existing data must have no overlapping periods; there were 0 on 2026-11-20.

## 2. Backup (immediately before)

1. Stop the app (close the `start-app` window) so nothing is written during the backup.
2. Back up to a durable folder (not a temp folder):
   ```
   "C:\Program Files\PostgreSQL\17\bin\pg_dump.exe" -h 127.0.0.1 -p 5433 -U musagh_admin -d musagh -F c -f D:\musagh-backups\musagh-before-009.dump
   ```
3. Verify the file before going on:
   - `pg_restore --list D:\musagh-backups\musagh-before-009.dump` shows `dbname: musagh` and the table data entries.
   - Restore it into a **new** database and compare the row counts of `shops`, `subscriptions`, `accounts`, `sales`
     and `activity_log` with the real ones:
     ```
     createdb -h 127.0.0.1 -p 5433 -U musagh_admin -O musagh_app musagh_restore_check
     pg_restore -h 127.0.0.1 -p 5433 -U musagh_admin --no-owner --role=musagh_app -d musagh_restore_check D:\musagh-backups\musagh-before-009.dump
     ```
   - Drop `musagh_restore_check` afterwards.
4. Note these values to compare after activation:
   ```sql
   SELECT md5(string_agg(x::text, '|' ORDER BY x::text)) FROM (SELECT id, shop_id, plan, start_date, end_date, source, created_by, renewal_key, created_at FROM subscriptions) x;
   ```

## 3. Activate

1. `C:\xampp\php\php.exe musagh-php\database\migrate.php` → `Applying 009_subscription_billing.sql ... Done: 1 migration(s) applied.`
2. Run it again → `The database is up to date.`
3. Run the md5 query again: it must be the same value as before.
4. Start the app. Nothing is restricted yet: the access policy starts as `not_configured`.

## 4. Settings needed before any invoice

Billing refuses priced periods until these are set (`BILLING_NOT_CONFIGURED` / `PRICE_NOT_CONFIGURED`).

| Where | Setting | Required |
|---|---|---|
| Billing settings | Company name, Arabic and English | yes |
| Billing settings | Subscription tax: *no tax*, or *VAT* + rate + VAT number | yes (owner decision) |
| Billing settings | Payment terms (days), grace days, reminder days | defaults 0 / 0 / 30,7,1 |
| Billing settings | Access policy: `warn_only` or `restrict` | yes for paid periods (`not_configured` = no paid invoice; nobody restricted) |
| Plans & prices | Monthly and/or annual price of each plan you sell | yes, per plan |
| Plans & prices | Branch and user limits | yes for paid periods (`PLAN_NOT_CONFIGURED` otherwise) |
| Plans & prices | Enforced modules (reports, insights, transfers, customer display) | yes for paid periods: choose *configured* and tick the modules |
| Task Scheduler | Daily `C:\xampp\php\php.exe musagh-php\scripts\subscription-reminders.php` | optional (in-app reminders only) |

So nothing "not configured" can be sold by accident as an unlimited, never-restricted paid subscription. Older periods
keep their access (version 1, modules not configured = all on; policy not configured = nobody restricted).
Free periods need no price or settings. They are only possible with the "free" box ticked, a reason and the confirmation.

## 5. After activation, quick checks

- `/admin-renewals.php` opens; older periods show *unknown* price and payment (never 0 or paid).
- Registering a shop asks for a plan version and cycle. Without a price it refuses, unless the free box, a reason
  and the confirmation are given.
- No shop is restricted: the policy is `not_configured`, and plan modules are not configured.

## 6. Rollback

Preferred: stop the app, then restore the backup taken in step 2 into a new database. Switch the app to it
(`database.name` in `config/config.local.php`), or rename the databases. Restore the previous code at the same time.

In place (loses every plan, invoice, payment, event and free period recorded since activation; old code required):
use the SQL in `docs/subscription-billing.md` → *Backup, migration and rollback*.

Before it, check what has been created since activation:

```sql
SELECT COUNT(*) FROM subscriptions WHERE source = 'new' OR is_complimentary OR plan NOT IN ('basic', 'professional', 'enterprise') OR voided;
```

Rows found there block the old checks and must be decided first. The rollback SQL does not delete them.
