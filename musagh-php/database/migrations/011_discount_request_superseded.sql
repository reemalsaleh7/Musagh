-- Discount requests that were replaced (the item was scanned again, or a newer request for it was sent) are marked
-- 'superseded' so the manager can no longer act on them. Applied by database/migrate.php (transaction, once).
-- Only widens the allowed statuses and adds one nullable column: no existing row is changed.

ALTER TABLE discount_approvals DROP CONSTRAINT IF EXISTS discount_approvals_status_check;
ALTER TABLE discount_approvals ADD CONSTRAINT discount_approvals_status_check
    CHECK (status IN ('pending', 'approved', 'rejected', 'used', 'superseded'));
ALTER TABLE discount_approvals ADD COLUMN IF NOT EXISTS superseded_at TIMESTAMPTZ;
