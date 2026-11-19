-- Platform administrator: manual subscription renewals (FR30).
-- Applied by database/migrate.php (inside a transaction, only once). Existing subscriptions are not changed.
--
-- A renewal never overwrites a subscription: it adds a NEW row, so the full history is kept.

ALTER TABLE subscriptions
    ADD COLUMN source       TEXT NOT NULL DEFAULT 'registration'
                            CHECK (source IN ('registration', 'renewal')),
    ADD COLUMN created_by   BIGINT REFERENCES accounts(id),   -- The administrator who added it (NULL for older rows)
    -- A random key sent by the Renew dialog. The same key twice means the same request was submitted
    -- twice (double click, slow network), so only one subscription is created.
    ADD COLUMN renewal_key  TEXT UNIQUE;

-- Two subscriptions of the same shop must never overlap (end dates are included in the period).
-- btree_gist lets one rule compare the shop ID (=) and the date ranges (&& = overlaps) together.
CREATE EXTENSION IF NOT EXISTS btree_gist;
ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_no_overlap
    EXCLUDE USING gist (shop_id WITH =, daterange(start_date, end_date, '[]') WITH &&);
