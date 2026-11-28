-- Sale recorded by mistake, with NO money received: a cancellation ("void"), not a refund (after 015 / 016).
-- A void reuses the return path (one per sold line, approved by the manager, completed by the branch that confirms the
-- item is on hand), but it is NOT a payout: no money leaves the register. Its amount is taken off the sales of the
-- shift the sale belongs to (src/cash_register.php), and the item comes back to stock. Nothing is deleted.
--   kind = 'return'  the existing returns: the original amount is refunded (refund_method = how it is paid back)
--   kind = 'void'    the sale is cancelled: refund_method stays NULL, register_session_id = the SALE's shift
-- Every existing row is a return (the default). No existing row is changed.

ALTER TABLE return_requests ADD COLUMN IF NOT EXISTS kind TEXT NOT NULL DEFAULT 'return';
ALTER TABLE return_requests DROP CONSTRAINT IF EXISTS return_requests_kind_check;
ALTER TABLE return_requests ADD CONSTRAINT return_requests_kind_check CHECK (kind IN ('return', 'void'));
-- A void never has a refund method (no money moved)
ALTER TABLE return_requests DROP CONSTRAINT IF EXISTS return_requests_void_no_refund;
ALTER TABLE return_requests ADD CONSTRAINT return_requests_void_no_refund CHECK (
    kind = 'return' OR refund_method IS NULL);

