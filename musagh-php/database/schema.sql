-- =====================================================================
-- Musagh database schema (PostgreSQL 14+)
--
-- Conventions
--   * Money is stored as whole fils (1 BHD = 1000 fils) in BIGINT columns ending in _fils.
--   * Gold weight is stored as whole milligrams in columns ending in _mg.
--   * Percentages are stored as basis points (1% = 100 bp) in columns ending in _bp.
--   * All times are TIMESTAMPTZ (stored in UTC, shown in Asia/Bahrain).
--   * Requirement numbers (FR/NFR/DR) refer to the Senior Project Documentation.
--
-- Forecasting and AI tables are added in a later stage, after the method is chosen.
-- =====================================================================

BEGIN;

-- ---------------------------------------------------------------------
-- Shops and subscriptions (FR02, FR03, FR29, FR30)
-- ---------------------------------------------------------------------
CREATE TABLE shops (
    id                  BIGSERIAL PRIMARY KEY,
    name_ar             TEXT NOT NULL,
    name_en             TEXT NOT NULL,
    cr_number           TEXT NOT NULL UNIQUE,          -- Commercial registration number
    address_ar          TEXT NOT NULL DEFAULT '',
    address_en          TEXT NOT NULL DEFAULT '',
    phone               TEXT NOT NULL DEFAULT '',
    email               TEXT NOT NULL DEFAULT '',
    status              TEXT NOT NULL DEFAULT 'pending_activation'
                        CHECK (status IN ('pending_activation', 'active', 'suspended')),
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE subscriptions (
    id                  BIGSERIAL PRIMARY KEY,
    shop_id             BIGINT NOT NULL REFERENCES shops(id),
    plan                TEXT NOT NULL CHECK (plan IN ('basic', 'professional', 'enterprise')),
    start_date          DATE NOT NULL,
    end_date            DATE NOT NULL,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
    CHECK (end_date >= start_date)
);

-- ---------------------------------------------------------------------
-- Branches (FR05, FR08)
-- ---------------------------------------------------------------------
CREATE TABLE branches (
    id                  BIGSERIAL PRIMARY KEY,
    shop_id             BIGINT NOT NULL REFERENCES shops(id),
    name_ar             TEXT NOT NULL,
    name_en             TEXT NOT NULL,
    address_ar          TEXT NOT NULL DEFAULT '',
    address_en          TEXT NOT NULL DEFAULT '',
    phone               TEXT NOT NULL DEFAULT '',
    discount_limit_bp   INTEGER NOT NULL DEFAULT 0 CHECK (discount_limit_bp BETWEEN 0 AND 10000),
    is_active           BOOLEAN NOT NULL DEFAULT TRUE,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------
-- Accounts (FR01, FR04, FR06, NFR02)
--   admin   : platform administrator, no shop
--   manager : one shop, all of its branches
--   branch  : one shared employee account per branch, with permissions
-- ---------------------------------------------------------------------
CREATE TABLE accounts (
    id                      BIGSERIAL PRIMARY KEY,
    role                    TEXT NOT NULL CHECK (role IN ('admin', 'manager', 'branch')),
    shop_id                 BIGINT REFERENCES shops(id),
    branch_id               BIGINT REFERENCES branches(id),
    display_name_ar         TEXT NOT NULL,
    display_name_en         TEXT NOT NULL,
    email                   TEXT NOT NULL,
    phone                   TEXT NOT NULL DEFAULT '',
    password_hash           TEXT,                       -- NULL until the account is activated
    status                  TEXT NOT NULL DEFAULT 'invited'
                            CHECK (status IN ('invited', 'active', 'disabled')),
    -- Branch account permissions (ignored for managers and admins)
    can_register_inventory  BOOLEAN NOT NULL DEFAULT FALSE,
    can_transfer            BOOLEAN NOT NULL DEFAULT FALSE,
    can_sell                BOOLEAN NOT NULL DEFAULT FALSE,
    can_print_invoices      BOOLEAN NOT NULL DEFAULT FALSE,
    can_use_support         BOOLEAN NOT NULL DEFAULT FALSE,
    created_at              TIMESTAMPTZ NOT NULL DEFAULT now(),
    last_login_at           TIMESTAMPTZ,
    -- Each role is linked to exactly the right records
    CHECK (
        (role = 'admin'   AND shop_id IS NULL     AND branch_id IS NULL) OR
        (role = 'manager' AND shop_id IS NOT NULL AND branch_id IS NULL) OR
        (role = 'branch'  AND shop_id IS NOT NULL AND branch_id IS NOT NULL)
    ),
    CHECK (status <> 'active' OR password_hash IS NOT NULL)
);

-- Emails are unique regardless of letter case
CREATE UNIQUE INDEX accounts_email_unique ON accounts (lower(email));
-- One shared employee account per branch (FR06)
CREATE UNIQUE INDEX accounts_one_per_branch ON accounts (branch_id) WHERE role = 'branch';

-- Activation and password-reset links. Only a SHA-256 hash of the token is stored.
CREATE TABLE account_tokens (
    id                  BIGSERIAL PRIMARY KEY,
    account_id          BIGINT NOT NULL REFERENCES accounts(id),
    purpose             TEXT NOT NULL CHECK (purpose IN ('activation', 'password_reset')),
    token_hash          TEXT NOT NULL UNIQUE,
    expires_at          TIMESTAMPTZ NOT NULL,
    used_at             TIMESTAMPTZ,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- Failed sign-in attempts, used to slow down password guessing
CREATE TABLE login_attempts (
    id                  BIGSERIAL PRIMARY KEY,
    email               TEXT NOT NULL,
    ip_address          TEXT NOT NULL,
    attempted_at        TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX login_attempts_lookup ON login_attempts (lower(email), attempted_at);
CREATE INDEX login_attempts_ip_lookup ON login_attempts (ip_address, attempted_at);

-- ---------------------------------------------------------------------
-- Shop pricing settings (FR07, DR03)
-- ---------------------------------------------------------------------
CREATE TABLE shop_settings (
    shop_id                 BIGINT PRIMARY KEY REFERENCES shops(id),
    making_basis            TEXT NOT NULL DEFAULT 'per_gram'
                            CHECK (making_basis IN ('per_gram', 'per_item', 'percent_gold')),
    making_value            BIGINT NOT NULL DEFAULT 0 CHECK (making_value >= 0),
    fees_default_fils       BIGINT NOT NULL DEFAULT 0 CHECK (fees_default_fils >= 0),
    tax_enabled             BOOLEAN NOT NULL DEFAULT TRUE,
    tax_rate_bp             INTEGER NOT NULL DEFAULT 1000 CHECK (tax_rate_bp BETWEEN 0 AND 10000),
    tax_base                TEXT NOT NULL DEFAULT 'value_add' CHECK (tax_base IN ('value_add', 'full')),
    rate_max_age_hours      INTEGER NOT NULL DEFAULT 24 CHECK (rate_max_age_hours > 0),
    return_window_hours     INTEGER NOT NULL DEFAULT 72 CHECK (return_window_hours > 0), -- DR08: 3 days
    updated_at              TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------
-- Gold items (FR09-FR12, DR04, DR05)
-- ---------------------------------------------------------------------
CREATE TABLE items (
    id                  BIGSERIAL PRIMARY KEY,
    code                TEXT NOT NULL UNIQUE,           -- Barcode value (Code 128)
    shop_id             BIGINT NOT NULL REFERENCES shops(id),
    branch_id           BIGINT NOT NULL REFERENCES branches(id), -- Current location
    item_type           TEXT NOT NULL CHECK (item_type IN ('ring', 'bracelet', 'necklace', 'earrings')),
    description_ar      TEXT NOT NULL DEFAULT '',
    description_en      TEXT NOT NULL DEFAULT '',
    photo_path          TEXT,
    karat               SMALLINT NOT NULL CHECK (karat IN (18, 21, 22, 24)),
    weight_mg           INTEGER NOT NULL CHECK (weight_mg > 0),
    supplier            TEXT NOT NULL DEFAULT '',
    cost_fils           BIGINT NOT NULL CHECK (cost_fils >= 0),
    making_basis        TEXT NOT NULL CHECK (making_basis IN ('per_gram', 'per_item', 'percent_gold')),
    making_value        BIGINT NOT NULL CHECK (making_value >= 0),
    fees_fils           BIGINT NOT NULL DEFAULT 0 CHECK (fees_fils >= 0),
    status              TEXT NOT NULL DEFAULT 'available'
                        CHECK (status IN ('available', 'sold', 'in_transit', 'pending_inspection')),
    created_by          BIGINT NOT NULL REFERENCES accounts(id),
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX items_branch_status ON items (branch_id, status);

-- ---------------------------------------------------------------------
-- Gold rates from the API (FR17, DR02)
-- ---------------------------------------------------------------------
CREATE TABLE gold_rates (
    id                      BIGSERIAL PRIMARY KEY,
    karat                   SMALLINT NOT NULL CHECK (karat IN (18, 21, 22, 24)),
    currency                TEXT NOT NULL DEFAULT 'BHD',
    unit                    TEXT NOT NULL DEFAULT 'g',
    price_per_unit_fils     BIGINT NOT NULL CHECK (price_per_unit_fils > 0),
    source                  TEXT NOT NULL,
    fetched_at              TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX gold_rates_latest ON gold_rates (currency, unit, karat, fetched_at DESC);

-- ---------------------------------------------------------------------
-- Discount approvals (FR08, DR07)
-- ---------------------------------------------------------------------
CREATE TABLE discount_approvals (
    id                  BIGSERIAL PRIMARY KEY,
    shop_id             BIGINT NOT NULL REFERENCES shops(id),
    branch_id           BIGINT NOT NULL REFERENCES branches(id),
    requested_by        BIGINT NOT NULL REFERENCES accounts(id),
    item_ids            BIGINT[] NOT NULL,
    subtotal_fils       BIGINT NOT NULL CHECK (subtotal_fils >= 0),
    discount_fils       BIGINT NOT NULL CHECK (discount_fils >= 0),
    quote_key           TEXT NOT NULL,                  -- Ties approval to one exact quote
    note                TEXT NOT NULL DEFAULT '',
    status              TEXT NOT NULL DEFAULT 'pending'
                        CHECK (status IN ('pending', 'approved', 'rejected', 'used')),
    decided_by          BIGINT REFERENCES accounts(id),
    decided_at          TIMESTAMPTZ,
    decision_reason     TEXT,
    requested_at        TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------
-- Sales and invoices (FR19, FR20, DR10, NFR04)
-- Shop, branch and seller details are copied into the sale so invoices never change.
-- ---------------------------------------------------------------------
CREATE TABLE sales (
    id                      BIGSERIAL PRIMARY KEY,
    invoice_no              TEXT NOT NULL UNIQUE,
    shop_id                 BIGINT NOT NULL REFERENCES shops(id),
    branch_id               BIGINT NOT NULL REFERENCES branches(id),
    account_id              BIGINT NOT NULL REFERENCES accounts(id),
    payment_method          TEXT NOT NULL CHECK (payment_method IN ('cash', 'card', 'bank_transfer')),
    payment_reference       TEXT NOT NULL DEFAULT '',
    customer_name           TEXT NOT NULL DEFAULT '',
    discount_approval_id    BIGINT REFERENCES discount_approvals(id),
    idempotency_key         TEXT NOT NULL UNIQUE,       -- Stops a double click creating two sales
    -- Totals
    gold_fils               BIGINT NOT NULL,
    making_fils             BIGINT NOT NULL,
    fees_fils               BIGINT NOT NULL,
    subtotal_fils           BIGINT NOT NULL,
    discount_fils           BIGINT NOT NULL,
    vat_fils                BIGINT NOT NULL,
    total_fils              BIGINT NOT NULL,
    -- Tax rule used
    tax_enabled             BOOLEAN NOT NULL,
    tax_rate_bp             INTEGER NOT NULL,
    tax_base                TEXT NOT NULL,
    -- Snapshots (DR10)
    shop_name_ar            TEXT NOT NULL,
    shop_name_en            TEXT NOT NULL,
    shop_cr_number          TEXT NOT NULL,
    shop_address_ar         TEXT NOT NULL,
    shop_address_en         TEXT NOT NULL,
    shop_phone              TEXT NOT NULL,
    shop_email              TEXT NOT NULL,
    branch_name_ar          TEXT NOT NULL,
    branch_name_en          TEXT NOT NULL,
    branch_address_ar       TEXT NOT NULL,
    branch_address_en       TEXT NOT NULL,
    branch_phone            TEXT NOT NULL,
    seller_name_ar          TEXT NOT NULL,
    seller_name_en          TEXT NOT NULL,
    created_at              TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX sales_branch_date ON sales (branch_id, created_at);

-- Per-shop invoice counters, used to number invoices without gaps or duplicates
CREATE TABLE invoice_counters (
    shop_id             BIGINT PRIMARY KEY REFERENCES shops(id),
    last_number         INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE sale_lines (
    id                  BIGSERIAL PRIMARY KEY,
    sale_id             BIGINT NOT NULL REFERENCES sales(id),
    item_id             BIGINT NOT NULL REFERENCES items(id),
    item_code           TEXT NOT NULL,
    item_type           TEXT NOT NULL,
    description_ar      TEXT NOT NULL,
    description_en      TEXT NOT NULL,
    karat               SMALLINT NOT NULL,
    weight_mg           INTEGER NOT NULL,
    gold_rate_id        BIGINT NOT NULL REFERENCES gold_rates(id),
    rate_source         TEXT NOT NULL,
    rate_fetched_at     TIMESTAMPTZ NOT NULL,
    karat_rate_fils     BIGINT NOT NULL,
    rate_derived        BOOLEAN NOT NULL,               -- TRUE when scaled from the 24K rate
    making_basis        TEXT NOT NULL,
    making_value        BIGINT NOT NULL,
    gold_fils           BIGINT NOT NULL,
    making_fils         BIGINT NOT NULL,
    fees_fils           BIGINT NOT NULL,
    subtotal_fils       BIGINT NOT NULL,
    discount_fils       BIGINT NOT NULL,
    taxable_fils        BIGINT NOT NULL,
    vat_fils            BIGINT NOT NULL,
    total_fils          BIGINT NOT NULL,                -- Original amount paid (DR08)
    cost_fils           BIGINT NOT NULL
);
CREATE INDEX sale_lines_sale ON sale_lines (sale_id);

-- ---------------------------------------------------------------------
-- Transfers between branches (FR13-FR15, DR06)
-- ---------------------------------------------------------------------
CREATE TABLE transfers (
    id                  BIGSERIAL PRIMARY KEY,
    shop_id             BIGINT NOT NULL REFERENCES shops(id),
    item_id             BIGINT NOT NULL REFERENCES items(id),
    from_branch_id      BIGINT NOT NULL REFERENCES branches(id),
    to_branch_id        BIGINT NOT NULL REFERENCES branches(id),
    status              TEXT NOT NULL DEFAULT 'in_transit'
                        CHECK (status IN ('in_transit', 'received', 'issue_reported', 'resolved')),
    note                TEXT NOT NULL DEFAULT '',
    dispatched_by       BIGINT NOT NULL REFERENCES accounts(id),
    dispatched_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
    received_by         BIGINT REFERENCES accounts(id),
    received_at         TIMESTAMPTZ,
    issue_reason        TEXT,
    issue_reported_by   BIGINT REFERENCES accounts(id),
    issue_reported_at   TIMESTAMPTZ,
    resolution_outcome  TEXT CHECK (resolution_outcome IN ('returned_to_source', 'received')),
    resolution_note     TEXT,
    resolved_by         BIGINT REFERENCES accounts(id),
    resolved_at         TIMESTAMPTZ,
    CHECK (from_branch_id <> to_branch_id)
);

-- ---------------------------------------------------------------------
-- Returns and refunds (FR21-FR23, DR08, DR09)
-- ---------------------------------------------------------------------
CREATE TABLE return_requests (
    id                  BIGSERIAL PRIMARY KEY,
    shop_id             BIGINT NOT NULL REFERENCES shops(id),
    branch_id           BIGINT NOT NULL REFERENCES branches(id),
    sale_id             BIGINT NOT NULL REFERENCES sales(id),
    sale_line_id        BIGINT NOT NULL REFERENCES sale_lines(id),
    item_id             BIGINT NOT NULL REFERENCES items(id),
    reason              TEXT NOT NULL,
    paid_fils           BIGINT NOT NULL,                -- Copied from sale_lines.total_fils
    status              TEXT NOT NULL DEFAULT 'pending'
                        CHECK (status IN ('pending', 'approved', 'rejected', 'refunded')),
    requested_by        BIGINT NOT NULL REFERENCES accounts(id),
    requested_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
    decided_by          BIGINT REFERENCES accounts(id),
    decided_at          TIMESTAMPTZ,
    decision_reason     TEXT,
    refund_fils         BIGINT,
    refund_method       TEXT CHECK (refund_method IN ('cash', 'card', 'bank_transfer')),
    item_condition      TEXT CHECK (item_condition IN ('good', 'damaged', 'needs_inspection')),
    restocked           BOOLEAN,
    refunded_by         BIGINT REFERENCES accounts(id),
    refunded_at         TIMESTAMPTZ
);
-- Only one open or completed return per sold line
CREATE UNIQUE INDEX return_requests_one_active_per_line
    ON return_requests (sale_line_id) WHERE status IN ('pending', 'approved', 'refunded');

-- ---------------------------------------------------------------------
-- Technical support (FR28)
-- ---------------------------------------------------------------------
CREATE TABLE support_tickets (
    id                  BIGSERIAL PRIMARY KEY,
    ticket_number       TEXT NOT NULL UNIQUE,
    shop_id             BIGINT NOT NULL REFERENCES shops(id),
    branch_id           BIGINT REFERENCES branches(id),
    account_id          BIGINT NOT NULL REFERENCES accounts(id),
    subject             TEXT NOT NULL,
    description         TEXT NOT NULL,
    status              TEXT NOT NULL DEFAULT 'open'
                        CHECK (status IN ('open', 'in_progress', 'resolved', 'closed')),
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE support_screenshots (
    id                  BIGSERIAL PRIMARY KEY,
    ticket_id           BIGINT NOT NULL REFERENCES support_tickets(id),
    file_path           TEXT NOT NULL,                  -- Stored outside the public folder
    uploaded_at         TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE support_replies (
    id                  BIGSERIAL PRIMARY KEY,
    ticket_id           BIGINT NOT NULL REFERENCES support_tickets(id),
    account_id          BIGINT NOT NULL REFERENCES accounts(id),
    message             TEXT NOT NULL,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------
-- Subscription renewals (FR29, FR30)
-- ---------------------------------------------------------------------
CREATE TABLE renewal_requests (
    id                  BIGSERIAL PRIMARY KEY,
    shop_id             BIGINT NOT NULL REFERENCES shops(id),
    subscription_id     BIGINT NOT NULL REFERENCES subscriptions(id),
    plan                TEXT NOT NULL CHECK (plan IN ('basic', 'professional', 'enterprise')),
    months              INTEGER NOT NULL CHECK (months BETWEEN 1 AND 36),
    note                TEXT NOT NULL DEFAULT '',
    status              TEXT NOT NULL DEFAULT 'pending'
                        CHECK (status IN ('pending', 'in_review', 'completed', 'rejected')),
    requested_by        BIGINT NOT NULL REFERENCES accounts(id),
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
    processed_by        BIGINT REFERENCES accounts(id),
    processed_at        TIMESTAMPTZ,
    admin_note          TEXT
);

-- ---------------------------------------------------------------------
-- Customer display sessions (iPad screen, customer-safe data only)
-- ---------------------------------------------------------------------
CREATE TABLE display_sessions (
    id                  BIGSERIAL PRIMARY KEY,
    token_hash          TEXT NOT NULL UNIQUE,
    shop_id             BIGINT NOT NULL REFERENCES shops(id),
    branch_id           BIGINT NOT NULL REFERENCES branches(id),
    account_id          BIGINT NOT NULL REFERENCES accounts(id),
    payload             JSONB NOT NULL DEFAULT '{"state":"waiting"}',
    payload_updated_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    expires_at          TIMESTAMPTZ NOT NULL,
    revoked             BOOLEAN NOT NULL DEFAULT FALSE,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------
-- Activity log (FR25)
-- ---------------------------------------------------------------------
CREATE TABLE activity_log (
    id                  BIGSERIAL PRIMARY KEY,
    shop_id             BIGINT REFERENCES shops(id),
    branch_id           BIGINT REFERENCES branches(id),
    account_id          BIGINT REFERENCES accounts(id),
    action              TEXT NOT NULL,                  -- e.g. 'sale_completed', 'login_succeeded'
    record_type         TEXT NOT NULL DEFAULT '',
    record_id           TEXT NOT NULL DEFAULT '',
    details             TEXT NOT NULL DEFAULT '',
    ip_address          TEXT NOT NULL DEFAULT '',
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX activity_log_shop_date ON activity_log (shop_id, created_at DESC);

COMMIT;
