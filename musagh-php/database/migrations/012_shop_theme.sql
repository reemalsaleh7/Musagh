-- Shop colour theme (Settings -> Shop identity), managed by the shop manager. Applied by database/migrate.php (once).
-- Two nullable columns: NULL = Musagh's default colours. No existing row is changed.
-- The application checks readability (WCAG AA) before saving (src/theme.php); the database checks the format.

ALTER TABLE shops ADD COLUMN IF NOT EXISTS theme_primary TEXT;
ALTER TABLE shops ADD COLUMN IF NOT EXISTS theme_accent  TEXT;
ALTER TABLE shops DROP CONSTRAINT IF EXISTS shops_theme_format;
ALTER TABLE shops ADD CONSTRAINT shops_theme_format
    CHECK ((theme_primary IS NULL OR theme_primary ~ '^#[0-9a-f]{6}$') AND (theme_accent IS NULL OR theme_accent ~ '^#[0-9a-f]{6}$'));
