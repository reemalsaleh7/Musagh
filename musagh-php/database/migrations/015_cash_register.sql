-- Cash register sessions, cash movements and closings (reconciliation) per branch.
-- The branch account is shared by the branch's employees: sessions, movements and closings belong to the branch
-- account; a typed name is kept only as an UNVERIFIED reference.
-- Existing rows are not changed: sales and refunds recorded before this migration keep register_session_id NULL
-- ("outside a register session" in reports). Amounts in fils (1 BHD = 1000).

CREATE TABLE IF NOT EXISTS cash_register_sessions (
    id                  BIGSERIAL PRIMARY KEY,
    shop_id             BIGINT NOT NULL REFERENCES shops(id),
    branch_id           BIGINT NOT NULL REFERENCES branches(id),
    -- open: takes sales, refunds and movements; closed: counted, waiting for the manager;
    -- returned: the manager asked for a corrected count; approved: final
    status              TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'closed', 'returned', 'approved')),
    business_date       DATE NOT NULL,                          -- Bahrain date the session was opened
    opening_cash_fils   BIGINT NOT NULL CHECK (opening_cash_fils >= 0),
    opened_by           BIGINT NOT NULL REFERENCES accounts(id), -- the (shared) branch account
    opened_by_name      TEXT NOT NULL DEFAULT '',               -- typed by the person, not verified
    opened_at           TIMESTAMPTZ NOT NULL DEFAULT now(),
    closed_at           TIMESTAMPTZ,                            -- first closing submitted
    current_closing_id  BIGINT                                  -- latest closing revision (set after it exists)
);
-- One active (open) session per branch at a time; several sessions per day are allowed
CREATE UNIQUE INDEX IF NOT EXISTS cash_register_one_open_session ON cash_register_sessions (branch_id) WHERE status = 'open';
CREATE INDEX IF NOT EXISTS cash_register_sessions_shop_date ON cash_register_sessions (shop_id, business_date);

CREATE TABLE IF NOT EXISTS cash_register_movements (
    id                  BIGSERIAL PRIMARY KEY,
    session_id          BIGINT NOT NULL REFERENCES cash_register_sessions(id),
    shop_id             BIGINT NOT NULL REFERENCES shops(id),
    branch_id           BIGINT NOT NULL REFERENCES branches(id),
    kind                TEXT NOT NULL CHECK (kind IN ('cash_in', 'cash_out')),
    amount_fils         BIGINT NOT NULL CHECK (amount_fils > 0),
    reason              TEXT NOT NULL CHECK (length(btrim(reason)) > 0),
    entered_by_name     TEXT NOT NULL DEFAULT '',               -- not verified
    account_id          BIGINT NOT NULL REFERENCES accounts(id),
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS cash_register_movements_session ON cash_register_movements (session_id);

-- Each closing count is a revision: a correction adds a new row, earlier rows are never edited (except their review)
CREATE TABLE IF NOT EXISTS cash_register_closings (
    id                      BIGSERIAL PRIMARY KEY,
    session_id              BIGINT NOT NULL REFERENCES cash_register_sessions(id),
    shop_id                 BIGINT NOT NULL REFERENCES shops(id),
    branch_id               BIGINT NOT NULL REFERENCES branches(id),
    revision                INTEGER NOT NULL CHECK (revision >= 1),
    -- Snapshot of the session's figures when the count was submitted
    opening_cash_fils       BIGINT NOT NULL,
    cash_sales_fils         BIGINT NOT NULL,
    cash_sales_count        INTEGER NOT NULL,
    card_sales_fils         BIGINT NOT NULL,
    card_sales_count        INTEGER NOT NULL,
    bank_sales_fils         BIGINT NOT NULL,
    bank_sales_count        INTEGER NOT NULL,
    gross_sales_fils        BIGINT NOT NULL,                    -- invoice totals (VAT included, after discounts)
    discount_fils           BIGINT NOT NULL,
    vat_fils                BIGINT NOT NULL,
    cash_refunds_fils       BIGINT NOT NULL,
    card_refunds_fils       BIGINT NOT NULL,
    bank_refunds_fils       BIGINT NOT NULL,
    refunds_count           INTEGER NOT NULL,
    cash_in_fils            BIGINT NOT NULL,
    cash_out_fils           BIGINT NOT NULL,
    expected_cash_fils      BIGINT NOT NULL,
    -- The count
    counted_cash_fils       BIGINT NOT NULL CHECK (counted_cash_fils >= 0),
    denominations           JSONB,                              -- optional count per note / coin
    difference_fils         BIGINT NOT NULL,                    -- counted − expected
    result                  TEXT NOT NULL CHECK (result IN ('balanced', 'shortage', 'surplus')),
    note                    TEXT NOT NULL DEFAULT '',
    counted_by_name         TEXT NOT NULL DEFAULT '',           -- not verified
    submitted_by            BIGINT NOT NULL REFERENCES accounts(id),
    submitted_at            TIMESTAMPTZ NOT NULL DEFAULT now(),
    -- Manager review of this revision
    review_status           TEXT NOT NULL DEFAULT 'pending' CHECK (review_status IN ('pending', 'approved', 'returned')),
    reviewed_by             BIGINT REFERENCES accounts(id),
    reviewed_at             TIMESTAMPTZ,
    review_note             TEXT NOT NULL DEFAULT '',
    UNIQUE (session_id, revision)
);

DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'cash_register_sessions_current_closing_fk') THEN
        ALTER TABLE cash_register_sessions ADD CONSTRAINT cash_register_sessions_current_closing_fk
            FOREIGN KEY (current_closing_id) REFERENCES cash_register_closings(id);
    END IF;
END $$;

-- Which session took each sale / refund (NULL = recorded outside a register session, e.g. before this feature)
ALTER TABLE sales ADD COLUMN IF NOT EXISTS register_session_id BIGINT REFERENCES cash_register_sessions(id);
ALTER TABLE return_requests ADD COLUMN IF NOT EXISTS register_session_id BIGINT REFERENCES cash_register_sessions(id);
CREATE INDEX IF NOT EXISTS sales_register_session ON sales (register_session_id) WHERE register_session_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS return_requests_register_session ON return_requests (register_session_id) WHERE register_session_id IS NOT NULL;

-- Shop setting: when on, a branch cannot sell or refund without an open register session (off for existing shops)
ALTER TABLE shop_settings ADD COLUMN IF NOT EXISTS require_open_register BOOLEAN NOT NULL DEFAULT FALSE;
