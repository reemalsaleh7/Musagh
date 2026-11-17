-- Live gold prices per karat from GoldApi.dev (24K, 22K, 21K, 18K and 14K in BHD per gram).
-- Applied by database/migrate.php (inside a transaction, only once). Existing rows are kept.

-- Every call to the gold price provider: when, whether it worked, and when the next call is allowed.
-- Used to respect the provider's rate limits, and to tell users when the provider is unavailable.
CREATE TABLE gold_price_fetch_attempts (
    id                   BIGSERIAL PRIMARY KEY,
    attempted_at         TIMESTAMPTZ NOT NULL,
    provider             TEXT NOT NULL,
    requests_made        SMALLINT NOT NULL DEFAULT 0 CHECK (requests_made >= 0),   -- HTTP calls sent to the provider
    succeeded            BOOLEAN NOT NULL,
    http_status          SMALLINT,                    -- Last HTTP status received (NULL = no answer)
    error_code           TEXT,                        -- e.g. PROVIDER_HTTP_429, INVALID_RESPONSE (NULL on success)
    next_allowed_at      TIMESTAMPTZ,                 -- From Retry-After / back-off; no call before this time
    requests_remaining   INTEGER                      -- X-RateLimit-Remaining reported by the provider
);
CREATE INDEX gold_price_fetch_attempts_latest ON gold_price_fetch_attempts (attempted_at DESC, id DESC);

-- 14K is shown on the Gold Prices page (display only: items still allow 18, 21, 22 and 24 only).
ALTER TABLE gold_rates DROP CONSTRAINT gold_rates_karat_check;
ALTER TABLE gold_rates ADD CONSTRAINT gold_rates_karat_check CHECK (karat IN (14, 18, 21, 22, 24));

-- The karat rows saved from one provider answer share the same fetch attempt.
-- NULL for older rows (gold-api.com saved only the 24K rate).
ALTER TABLE gold_rates
    ADD COLUMN fetch_attempt_id BIGINT REFERENCES gold_price_fetch_attempts(id);
CREATE INDEX gold_rates_fetch_attempt ON gold_rates (fetch_attempt_id);
