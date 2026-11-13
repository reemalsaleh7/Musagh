-- Stage 4: details of each fetched gold rate, and numbering for item codes.
-- Applied by database/migrate.php (inside a transaction, only once).

-- Keep everything needed to show and check where a rate came from (FR17, DR02)
ALTER TABLE gold_rates
    ADD COLUMN spot_usd_per_ounce  NUMERIC(12, 4),   -- Price returned by the provider (USD per troy ounce)
    ADD COLUMN usd_to_bhd          NUMERIC(10, 6),   -- Conversion rate used (official peg)
    ADD COLUMN provider_updated_at TIMESTAMPTZ;      -- When the provider last updated the price

-- Item codes MS-10001, MS-10002, ... (same style as the original app). One sequence for all shops,
-- so every barcode is unique across the platform (DR04).
CREATE SEQUENCE item_code_seq START 10001;

CREATE INDEX items_shop_created ON items (shop_id, created_at DESC);
