-- Customer display: a read-only screen for the customer, paired with ONE cashier sign-in session.
-- Applied by database/migrate.php (inside a transaction, only once). No existing table is changed.
--
-- Pairing is never by branch or branch account: several cashiers may share one branch account,
-- so each display belongs to the browser session of the cashier who opened it (cashier_key_hash).

CREATE TABLE customer_display_sessions (
    id                  BIGSERIAL PRIMARY KEY,
    token_hash          TEXT NOT NULL UNIQUE,          -- SHA-256 of the display token (the token itself is never stored)
    cashier_key_hash    TEXT NOT NULL,                 -- SHA-256 of a random key kept only in the cashier's PHP session
    account_id          BIGINT NOT NULL REFERENCES accounts(id),
    shop_id             BIGINT NOT NULL REFERENCES shops(id),
    branch_id           BIGINT NOT NULL REFERENCES branches(id),
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
    expires_at          TIMESTAMPTZ NOT NULL,
    revoked_at          TIMESTAMPTZ,                   -- Set on logout, re-pairing, or loss of access
    -- What the customer sees (customer-facing values only), and its version for the display
    state               JSONB NOT NULL DEFAULT '{"mode": "welcome"}',
    state_version       BIGINT NOT NULL DEFAULT 1,
    last_cashier_seq    BIGINT NOT NULL DEFAULT 0,     -- Newest cashier update applied (older ones are ignored)
    last_cashier_seen_at TIMESTAMPTZ NOT NULL DEFAULT now()   -- Heartbeat: an absent cashier makes the display "not connected"
);

CREATE INDEX customer_display_sessions_cashier ON customer_display_sessions (cashier_key_hash) WHERE revoked_at IS NULL;
