-- Platform administrator: suspend / reactivate shops and cancel pending registrations.
-- Applied by database/migrate.php (inside a transaction, only once). Existing shops are not changed.

-- New status 'cancelled': a registration that was cancelled before the manager activated it.
-- The row is kept (never deleted) so the audit trail stays complete.
ALTER TABLE shops DROP CONSTRAINT shops_status_check;
ALTER TABLE shops ADD CONSTRAINT shops_status_check
    CHECK (status IN ('pending_activation', 'active', 'suspended', 'cancelled'));

-- Why, when and by whom the status was last changed (shown to the administrator).
-- The full history of every change is in activity_log.
ALTER TABLE shops
    ADD COLUMN status_reason      TEXT NOT NULL DEFAULT '',
    ADD COLUMN status_changed_at  TIMESTAMPTZ,
    ADD COLUMN status_changed_by  BIGINT REFERENCES accounts(id);
