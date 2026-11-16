-- Atomic retry protection for employee business operations. Existing sales keys alone
-- cannot detect a changed retry payload, and support/transfer requests have no retry key.
CREATE TABLE employee_operation_requests (
    account_id BIGINT NOT NULL REFERENCES accounts(id),
    operation TEXT NOT NULL,
    request_key VARCHAR(128) NOT NULL,
    shop_id BIGINT NOT NULL REFERENCES shops(id),
    branch_id BIGINT NOT NULL REFERENCES branches(id),
    payload_hash TEXT NOT NULL,
    response JSONB,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (account_id, operation, request_key)
);
