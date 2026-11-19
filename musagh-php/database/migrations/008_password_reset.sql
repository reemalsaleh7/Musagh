-- Self-service password reset (admins and shop managers).
-- Applied by database/migrate.php (inside a transaction, only once). Adds indexes only:
-- no table, column or row is changed or removed, and IF NOT EXISTS makes it safe to re-run.
--
-- account_tokens already allows purpose 'password_reset'. Sessions are invalidated after a reset
-- through a fingerprint of the password hash kept in the PHP session (see src/session.php),
-- so no new column is needed.

-- Per-account reset limit and "cancel older links" (src/password_reset.php)
CREATE INDEX IF NOT EXISTS account_tokens_account_purpose
    ON account_tokens (account_id, purpose, created_at);

-- Per-IP reset request limit
CREATE INDEX IF NOT EXISTS activity_log_action_ip_date
    ON activity_log (action, ip_address, created_at);
