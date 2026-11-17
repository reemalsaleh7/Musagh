-- Durable retry protection shared by Quick Entry and CSV/XLSX registration.
-- The reservation, items, audit entries and saved response commit together.
-- A concurrent INSERT for the same account/key waits for that transaction.
CREATE TABLE inventory_registration_requests (
    account_id       BIGINT NOT NULL REFERENCES accounts(id),
    idempotency_key  VARCHAR(128) NOT NULL,
    shop_id          BIGINT NOT NULL REFERENCES shops(id),
    branch_id        BIGINT NOT NULL REFERENCES branches(id),
    payload_hash     TEXT NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    response         JSONB,
    created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (account_id, idempotency_key)
);
