-- Shop and branch logos (manager-managed). Applied by database/migrate.php (inside a transaction, only once).
-- Adds two nullable columns; no existing row, invoice or financial record is changed.
--
-- logo_path: a file name chosen by the server (never the uploaded name), stored outside the public folder
--            (storage/uploads/logos/) and served only by public/logo.php to accounts of the same shop.
-- logo_updated_at: changes with every upload, so the browser fetches the new picture (cache key).
-- Fallback when showing a logo: branch logo -> shop logo -> the original Musagh logo.

ALTER TABLE shops    ADD COLUMN IF NOT EXISTS logo_path       TEXT;
ALTER TABLE shops    ADD COLUMN IF NOT EXISTS logo_updated_at TIMESTAMPTZ;
ALTER TABLE branches ADD COLUMN IF NOT EXISTS logo_path       TEXT;
ALTER TABLE branches ADD COLUMN IF NOT EXISTS logo_updated_at TIMESTAMPTZ;

-- Only server-generated names: "<shop|branch>-<id>-<12 hex>.<png|jpg|webp>"
ALTER TABLE shops DROP CONSTRAINT IF EXISTS shops_logo_path_format;
ALTER TABLE shops ADD CONSTRAINT shops_logo_path_format
    CHECK (logo_path IS NULL OR logo_path ~ '^shop-[0-9]+-[0-9a-f]{12}\.(png|jpg|webp)$');
ALTER TABLE branches DROP CONSTRAINT IF EXISTS branches_logo_path_format;
ALTER TABLE branches ADD CONSTRAINT branches_logo_path_format
    CHECK (logo_path IS NULL OR logo_path ~ '^branch-[0-9]+-[0-9a-f]{12}\.(png|jpg|webp)$');
