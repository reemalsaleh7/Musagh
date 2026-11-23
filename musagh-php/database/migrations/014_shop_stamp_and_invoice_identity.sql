-- Shop stamp and a fixed invoice identity. Applied by database/migrate.php (once). Nothing existing is changed.
--
-- shops.stamp_path / stamp_enabled: the shop's real stamp (uploaded by the manager in Settings -> Shop identity) and
--   whether it is printed on NEW invoices. Off by default.
-- sales.invoice_logo_path / invoice_stamp_path: copies of the logo and (if enabled) the stamp taken when the invoice was
--   issued, so a later change of identity never changes an issued invoice. NULL for invoices issued before this
--   migration: no historical logo or stamp is invented for them (the shop / branch names, address, phone, e-mail and
--   CR shown on an invoice were already saved with each sale).

ALTER TABLE shops ADD COLUMN IF NOT EXISTS stamp_path TEXT;
ALTER TABLE shops ADD COLUMN IF NOT EXISTS stamp_enabled BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE sales ADD COLUMN IF NOT EXISTS invoice_logo_path TEXT;
ALTER TABLE sales ADD COLUMN IF NOT EXISTS invoice_stamp_path TEXT;
