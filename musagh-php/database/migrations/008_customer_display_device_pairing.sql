-- Customer display on ANOTHER device (e.g. an iPad on the shop's Wi-Fi), paired with a QR code.
-- Applied by database/migrate.php (inside a transaction, only once). Existing rows and data are not changed.
--
-- The QR code never carries the display token. It carries a one-time pairing code that works for a few minutes:
-- the device exchanges it once for its own display token, and the code is then erased. A photo of the QR code
-- taken later is useless. Displays opened as a window on the cashier's computer never have a pairing code.

ALTER TABLE customer_display_sessions
    ADD COLUMN pairing_code_hash TEXT,          -- SHA-256 of the one-time pairing code (NULL once used, or never set)
    ADD COLUMN pairing_until     TIMESTAMPTZ;   -- The code stops working after this time

CREATE UNIQUE INDEX customer_display_sessions_pairing ON customer_display_sessions (pairing_code_hash) WHERE pairing_code_hash IS NOT NULL;
