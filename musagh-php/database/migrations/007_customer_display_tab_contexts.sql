-- Customer display: one independent cashier context PER TAB (not per PHP session).
-- Applied by database/migrate.php (inside a transaction, only once).
--
-- Tabs of one browser share the PHP session, so the session alone cannot tell two cashier tabs apart.
-- Each display now also belongs to a server-issued context key (kept by ONE tab) and a tab nonce that
-- the server rotates when a tab loads, so a duplicated tab can never silently use the same display.

ALTER TABLE customer_display_sessions
    ADD COLUMN context_key_hash TEXT,   -- SHA-256 of the context key held by one cashier tab
    ADD COLUMN tab_nonce_hash   TEXT;   -- SHA-256 of that tab's current nonce (rotated on every tab load)

-- Displays opened before this change have no context and could not be told apart: stop them.
UPDATE customer_display_sessions SET revoked_at = now() WHERE context_key_hash IS NULL AND revoked_at IS NULL;

CREATE INDEX customer_display_sessions_context ON customer_display_sessions (context_key_hash) WHERE revoked_at IS NULL;
