-- Subscription plans, versioned prices, subscription invoices, manual payments, events and reminders.
-- Applied by database/migrate.php (inside a transaction, only once). Written to be safe to run again
-- (IF NOT EXISTS / ON CONFLICT), and it only ADDS: no existing row is deleted and no amount is invented.
--
-- Existing subscriptions keep their plan (basic / professional / enterprise) and dates. Their price, billing
-- cycle, tax and payments were never recorded, so those stay NULL = "unknown", and they get no invoice.
-- Platform subscription billing is separate from the jewellery sales tables (sales, sale_lines, invoice_counters).
-- See docs/subscription-billing.md for backup and rollback instructions.

-- ---------- Plans and their versions ----------
CREATE TABLE IF NOT EXISTS subscription_plans (
    id              BIGSERIAL PRIMARY KEY,
    code            TEXT NOT NULL UNIQUE CHECK (code ~ '^[a-z][a-z0-9_]{1,39}$'),
    status          TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived')),
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    created_by      BIGINT REFERENCES accounts(id),
    archived_at     TIMESTAMPTZ,
    archived_by     BIGINT REFERENCES accounts(id)
);

-- A change of name, features, limits or prices creates a NEW version. Subscriptions keep the version they were
-- agreed with, so editing a plan never changes an existing agreement, invoice or payment.
CREATE TABLE IF NOT EXISTS subscription_plan_versions (
    id                  BIGSERIAL PRIMARY KEY,
    plan_id             BIGINT NOT NULL REFERENCES subscription_plans(id),
    version             INTEGER NOT NULL CHECK (version >= 1),
    name_ar             TEXT NOT NULL,
    name_en             TEXT NOT NULL,
    features            JSONB NOT NULL DEFAULT '[]',          -- [{"ar": "...", "en": "..."}]
    max_branches        INTEGER CHECK (max_branches >= 1),    -- NULL: no limit configured (shown as such)
    max_users           INTEGER CHECK (max_users >= 1),       -- NULL: no limit configured
    monthly_price_fils  BIGINT CHECK (monthly_price_fils >= 0),   -- NULL: price NOT configured (never 0 by default)
    annual_price_fils   BIGINT CHECK (annual_price_fils >= 0),
    note                TEXT NOT NULL DEFAULT '',
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
    created_by          BIGINT REFERENCES accounts(id),
    UNIQUE (plan_id, version)
);

INSERT INTO subscription_plans (code) VALUES ('basic'), ('professional'), ('enterprise') ON CONFLICT (code) DO NOTHING;
INSERT INTO subscription_plan_versions (plan_id, version, name_ar, name_en, note)
SELECT p.id, 1, v.name_ar, v.name_en, 'Created by migration 009 for the existing plan. Prices and limits were never recorded: not configured.'
  FROM subscription_plans p
  JOIN (VALUES ('basic', 'الأساسية', 'Basic'), ('professional', 'الاحترافية', 'Professional'), ('enterprise', 'المؤسسات', 'Enterprise'))
       AS v(code, name_ar, name_en) ON v.code = p.code
ON CONFLICT (plan_id, version) DO NOTHING;

-- Modules a plan switches on or off, ENFORCED on the server (reports, insights, transfers, customer_display):
-- {"reports": true, "transfers": false, ...}. NULL = not configured: nothing is switched off (the behaviour before 009).
-- The "features" list above is descriptive text only and is never enforced.
ALTER TABLE subscription_plan_versions ADD COLUMN IF NOT EXISTS modules JSONB
    CHECK (modules IS NULL OR jsonb_typeof(modules) = 'object');

-- ---------- Subscription periods: plan version, agreed price, cancellation ----------
-- The plan code may now be any plan of subscription_plans (instead of the three fixed names).
ALTER TABLE subscriptions DROP CONSTRAINT IF EXISTS subscriptions_plan_check;
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'subscriptions_plan_code_fkey') THEN
        ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_plan_code_fkey FOREIGN KEY (plan) REFERENCES subscription_plans(code);
    END IF;
END $$;
ALTER TABLE subscriptions DROP CONSTRAINT IF EXISTS subscriptions_source_check;
ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_source_check CHECK (source IN ('registration', 'renewal', 'new'));

ALTER TABLE subscriptions
    ADD COLUMN IF NOT EXISTS plan_version_id    BIGINT REFERENCES subscription_plan_versions(id),
    ADD COLUMN IF NOT EXISTS billing_cycle      TEXT CHECK (billing_cycle IN ('monthly', 'annual')),   -- NULL: unknown (older periods)
    ADD COLUMN IF NOT EXISTS cycles             INTEGER CHECK (cycles BETWEEN 1 AND 60),
    ADD COLUMN IF NOT EXISTS list_price_fils    BIGINT CHECK (list_price_fils >= 0),                 -- NULL: unknown
    ADD COLUMN IF NOT EXISTS discount_fils      BIGINT CHECK (discount_fils >= 0),
    ADD COLUMN IF NOT EXISTS discount_reason    TEXT,
    ADD COLUMN IF NOT EXISTS agreed_price_fils  BIGINT CHECK (agreed_price_fils >= 0),
    -- Cancellation: a period that had not started is VOIDED (kept, but gives no coverage); the period running on the
    -- effective date ends on that date (its original end is kept). Cancelling never refunds anything by itself.
    ADD COLUMN IF NOT EXISTS voided             BOOLEAN NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS original_end_date  DATE,
    ADD COLUMN IF NOT EXISTS cancelled_at       TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS cancelled_by       BIGINT REFERENCES accounts(id),
    ADD COLUMN IF NOT EXISTS cancel_reason      TEXT,
    -- A complimentary (free) period: chosen explicitly by a platform administrator with a reason. It has no invoice,
    -- its price is 0, and it is written to the subscription history and the activity log. Never a silent default.
    ADD COLUMN IF NOT EXISTS is_complimentary     BOOLEAN NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS complimentary_reason TEXT;
-- Every part is NOT NULL-safe on purpose (a CHECK that evaluates to NULL would let the row through).
ALTER TABLE subscriptions DROP CONSTRAINT IF EXISTS subscriptions_complimentary_reason;
ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_complimentary_reason
    CHECK (NOT is_complimentary OR (complimentary_reason IS NOT NULL AND length(btrim(complimentary_reason)) >= 5
                                    AND agreed_price_fils IS NOT NULL AND agreed_price_fils = 0));

-- Older periods: the plan code is known, so they point to version 1 of that plan. Money stays NULL (unknown).
UPDATE subscriptions s SET plan_version_id = v.id
  FROM subscription_plans p JOIN subscription_plan_versions v ON v.plan_id = p.id AND v.version = 1
 WHERE p.code = s.plan AND s.plan_version_id IS NULL;

-- Periods still never overlap, except a voided one (it gives no coverage and must not block a new period).
ALTER TABLE subscriptions DROP CONSTRAINT IF EXISTS subscriptions_no_overlap;
ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_no_overlap
    EXCLUDE USING gist (shop_id WITH =, daterange(start_date, end_date, '[]') WITH &&) WHERE (NOT voided);

-- ---------- Company details, subscription tax, payment and access policy (one row) ----------
CREATE TABLE IF NOT EXISTS subscription_billing_settings (
    id                   INTEGER PRIMARY KEY CHECK (id = 1),
    company_name_ar      TEXT NOT NULL DEFAULT '',
    company_name_en      TEXT NOT NULL DEFAULT '',
    company_cr_number    TEXT NOT NULL DEFAULT '',
    company_vat_number   TEXT NOT NULL DEFAULT '',
    company_address_ar   TEXT NOT NULL DEFAULT '',
    company_address_en   TEXT NOT NULL DEFAULT '',
    company_phone        TEXT NOT NULL DEFAULT '',
    company_email        TEXT NOT NULL DEFAULT '',
    -- Subscription tax is its OWN setting (not the jewellery sales VAT). NULL = not configured: invoices cannot be issued.
    tax_mode             TEXT CHECK (tax_mode IN ('none', 'vat')),
    tax_rate_bp          INTEGER CHECK (tax_rate_bp BETWEEN 0 AND 10000),
    payment_terms_days   INTEGER NOT NULL DEFAULT 0 CHECK (payment_terms_days BETWEEN 0 AND 120),
    grace_days           INTEGER NOT NULL DEFAULT 0 CHECK (grace_days BETWEEN 0 AND 60),
    -- What happens to a shop with no coverage or an overdue invoice: 'not_configured' (nothing is restricted, shown as
    -- a decision still to make), 'warn_only', or 'restrict' (after the grace days only the subscription pages work).
    access_enforcement   TEXT NOT NULL DEFAULT 'not_configured' CHECK (access_enforcement IN ('not_configured', 'warn_only', 'restrict')),
    reminder_days        INTEGER[] NOT NULL DEFAULT '{30,7,1}',
    updated_at           TIMESTAMPTZ,
    updated_by           BIGINT REFERENCES accounts(id)
);
INSERT INTO subscription_billing_settings (id) VALUES (1) ON CONFLICT (id) DO NOTHING;

-- ---------- Document numbers (separate from the shops' sales invoice numbers) ----------
CREATE TABLE IF NOT EXISTS subscription_document_counters (
    series       TEXT PRIMARY KEY,          -- e.g. 'invoice-2026', 'receipt-2026', 'credit-2026'
    last_number  BIGINT NOT NULL DEFAULT 0
);

-- ---------- Subscription invoices (one per paid period) ----------
CREATE TABLE IF NOT EXISTS subscription_invoices (
    id                BIGSERIAL PRIMARY KEY,
    invoice_number    TEXT NOT NULL UNIQUE,
    shop_id           BIGINT NOT NULL REFERENCES shops(id),
    subscription_id   BIGINT NOT NULL UNIQUE REFERENCES subscriptions(id),
    issue_date        DATE NOT NULL,
    due_date          DATE NOT NULL CHECK (due_date >= issue_date),
    list_price_fils   BIGINT NOT NULL CHECK (list_price_fils >= 0),
    discount_fils     BIGINT NOT NULL DEFAULT 0 CHECK (discount_fils >= 0 AND discount_fils <= list_price_fils),
    discount_reason   TEXT NOT NULL DEFAULT '',
    subtotal_fils     BIGINT NOT NULL CHECK (subtotal_fils >= 0),
    tax_mode          TEXT NOT NULL CHECK (tax_mode IN ('none', 'vat')),
    tax_rate_bp       INTEGER NOT NULL DEFAULT 0 CHECK (tax_rate_bp BETWEEN 0 AND 10000),
    tax_fils          BIGINT NOT NULL DEFAULT 0 CHECK (tax_fils >= 0),
    total_fils        BIGINT NOT NULL CHECK (total_fils = subtotal_fils + tax_fils),
    company           JSONB NOT NULL,      -- Snapshot of the company details at issue
    customer          JSONB NOT NULL,      -- Snapshot of the shop (name, CR, address)
    description       JSONB NOT NULL,      -- Plan name/version, billing cycle, period dates
    status            TEXT NOT NULL DEFAULT 'issued' CHECK (status IN ('issued', 'void')),
    void_reason       TEXT,
    voided_at         TIMESTAMPTZ,
    voided_by         BIGINT REFERENCES accounts(id),
    created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
    created_by        BIGINT REFERENCES accounts(id),
    CHECK (subtotal_fils = list_price_fils - discount_fils)
);
CREATE INDEX IF NOT EXISTS subscription_invoices_shop ON subscription_invoices (shop_id);

-- ---------- Manual payments and their corrections ----------
-- A posted payment is never edited or deleted: a correction is a 'reversal' row and money given back is a 'refund' row,
-- both linked to the payment and never larger than what is left of it.
CREATE TABLE IF NOT EXISTS subscription_payments (
    id                  BIGSERIAL PRIMARY KEY,
    document_number     TEXT NOT NULL UNIQUE,     -- Receipt number (payment) or credit note number (reversal / refund)
    invoice_id          BIGINT NOT NULL REFERENCES subscription_invoices(id),
    shop_id             BIGINT NOT NULL REFERENCES shops(id),
    kind                TEXT NOT NULL CHECK (kind IN ('payment', 'reversal', 'refund')),
    amount_fils         BIGINT NOT NULL CHECK (amount_fils > 0),
    entry_date          DATE NOT NULL,
    method              TEXT NOT NULL CHECK (method IN ('cash', 'bank_transfer', 'card_terminal', 'cheque', 'other')),
    reference           TEXT NOT NULL DEFAULT '',
    reason              TEXT NOT NULL DEFAULT '',
    related_payment_id  BIGINT REFERENCES subscription_payments(id),
    request_key         TEXT NOT NULL UNIQUE,     -- Sent by the form: the same request twice records once
    recorded_by         BIGINT NOT NULL REFERENCES accounts(id),
    recorded_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK ((kind = 'payment') = (related_payment_id IS NULL)),
    CHECK (kind = 'payment' OR reason <> '')
);
CREATE INDEX IF NOT EXISTS subscription_payments_invoice ON subscription_payments (invoice_id);

-- ---------- Subscription history (who, when, why) ----------
CREATE TABLE IF NOT EXISTS subscription_events (
    id               BIGSERIAL PRIMARY KEY,
    shop_id          BIGINT NOT NULL REFERENCES shops(id),
    subscription_id  BIGINT REFERENCES subscriptions(id),
    invoice_id       BIGINT REFERENCES subscription_invoices(id),
    payment_id       BIGINT REFERENCES subscription_payments(id),
    event_type       TEXT NOT NULL,
    effective_date   DATE,
    reason           TEXT NOT NULL DEFAULT '',
    details          JSONB NOT NULL DEFAULT '{}',
    actor_id         BIGINT REFERENCES accounts(id),
    created_at       TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS subscription_events_shop ON subscription_events (shop_id, created_at);

-- ---------- In-app reminders (no email or SMS is sent) ----------
CREATE TABLE IF NOT EXISTS subscription_notices (
    id           BIGSERIAL PRIMARY KEY,
    shop_id      BIGINT NOT NULL REFERENCES shops(id),
    kind         TEXT NOT NULL CHECK (kind IN ('expiry_reminder', 'expired', 'overdue')),
    dedupe_key   TEXT NOT NULL UNIQUE,     -- The same reminder is created only once
    days         INTEGER,                  -- Days left (reminder) or days late
    ref_date     DATE NOT NULL,            -- Coverage end or due date it is about
    created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
    read_at      TIMESTAMPTZ,
    read_by      BIGINT REFERENCES accounts(id)
);
CREATE INDEX IF NOT EXISTS subscription_notices_shop ON subscription_notices (shop_id, read_at);
