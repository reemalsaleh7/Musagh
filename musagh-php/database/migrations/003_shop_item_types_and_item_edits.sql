-- Stage 4 fixes: item types added by each shop, and editing saved items.
-- Applied by database/migrate.php (inside a transaction, only once). Existing items are not changed.

-- Item types a shop adds itself (e.g. anklet / خلخال). They are shared by all branches of the shop.
-- The four built-in types (ring, bracelet, necklace, earrings) stay in the code, not in this table.
-- An item stores a custom type as 'custom_<id>' in items.item_type.
CREATE TABLE item_types (
    id              BIGSERIAL PRIMARY KEY,
    shop_id         BIGINT NOT NULL REFERENCES shops(id),
    name_ar         TEXT NOT NULL,
    name_en         TEXT NOT NULL,
    -- Simplified spelling used to stop duplicates ("Anklet" = "anklet ", "خلخال" = "خلخـال")
    name_ar_key     TEXT NOT NULL,
    name_en_key     TEXT NOT NULL,
    created_by      BIGINT NOT NULL REFERENCES accounts(id),
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT item_types_unique_ar UNIQUE (shop_id, name_ar_key),
    CONSTRAINT item_types_unique_en UNIQUE (shop_id, name_en_key)
);

-- items.item_type may now also hold a shop's own type. The PHP code checks the type belongs to the shop.
ALTER TABLE items DROP CONSTRAINT items_item_type_check;
ALTER TABLE items ADD CONSTRAINT items_item_type_check
    CHECK (item_type IN ('ring', 'bracelet', 'necklace', 'earrings') OR item_type ~ '^custom_[0-9]+$');

-- When an item was last edited (NULL = never). The changes themselves are in activity_log.
ALTER TABLE items ADD COLUMN updated_at TIMESTAMPTZ;
