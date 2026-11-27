-- Manager review of register closings (after 015_cash_register.sql).
--  1. Notification kinds for the register (one notification per event: see dedupe_key in src/notifications.php).
--  2. Protection in the database itself:
--     - the figures and the count of a closing can never be changed (a correction is a NEW revision);
--     - a closing that was reviewed (approved / returned) cannot be changed at all;
--     - an approved session stays approved and keeps its opening cash.
--     Deleting rows is not blocked here (test fixtures are removed); the application never deletes them.

ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_kind_check;
ALTER TABLE notifications ADD CONSTRAINT notifications_kind_check CHECK (kind IN (
    'support_reply', 'support_ticket', 'approval_request', 'approval_decision',
    'register_closing', 'register_discrepancy', 'register_returned', 'register_overnight'));

CREATE OR REPLACE FUNCTION cash_register_closing_guard() RETURNS trigger AS $$
BEGIN
    IF OLD.review_status <> 'pending' THEN
        RAISE EXCEPTION 'cash register closing % was already reviewed and cannot be changed', OLD.id USING ERRCODE = 'check_violation';
    END IF;
    IF (NEW.session_id, NEW.shop_id, NEW.branch_id, NEW.revision, NEW.opening_cash_fils, NEW.cash_sales_fils, NEW.cash_sales_count,
        NEW.card_sales_fils, NEW.card_sales_count, NEW.bank_sales_fils, NEW.bank_sales_count, NEW.gross_sales_fils, NEW.discount_fils,
        NEW.vat_fils, NEW.cash_refunds_fils, NEW.card_refunds_fils, NEW.bank_refunds_fils, NEW.refunds_count, NEW.cash_in_fils,
        NEW.cash_out_fils, NEW.expected_cash_fils, NEW.counted_cash_fils, NEW.denominations, NEW.difference_fils, NEW.result, NEW.note,
        NEW.counted_by_name, NEW.submitted_by, NEW.submitted_at)
       IS DISTINCT FROM
       (OLD.session_id, OLD.shop_id, OLD.branch_id, OLD.revision, OLD.opening_cash_fils, OLD.cash_sales_fils, OLD.cash_sales_count,
        OLD.card_sales_fils, OLD.card_sales_count, OLD.bank_sales_fils, OLD.bank_sales_count, OLD.gross_sales_fils, OLD.discount_fils,
        OLD.vat_fils, OLD.cash_refunds_fils, OLD.card_refunds_fils, OLD.bank_refunds_fils, OLD.refunds_count, OLD.cash_in_fils,
        OLD.cash_out_fils, OLD.expected_cash_fils, OLD.counted_cash_fils, OLD.denominations, OLD.difference_fils, OLD.result, OLD.note,
        OLD.counted_by_name, OLD.submitted_by, OLD.submitted_at) THEN
        RAISE EXCEPTION 'the count and figures of cash register closing % cannot be changed', OLD.id USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS cash_register_closing_guard ON cash_register_closings;
CREATE TRIGGER cash_register_closing_guard BEFORE UPDATE ON cash_register_closings
    FOR EACH ROW EXECUTE FUNCTION cash_register_closing_guard();

CREATE OR REPLACE FUNCTION cash_register_session_guard() RETURNS trigger AS $$
BEGIN
    IF (NEW.shop_id, NEW.branch_id, NEW.opening_cash_fils, NEW.opened_by, NEW.opened_at) IS DISTINCT FROM
       (OLD.shop_id, OLD.branch_id, OLD.opening_cash_fils, OLD.opened_by, OLD.opened_at) THEN
        RAISE EXCEPTION 'the opening of cash register session % cannot be changed', OLD.id USING ERRCODE = 'check_violation';
    END IF;
    IF OLD.status = 'approved' AND NEW.status <> 'approved' THEN
        RAISE EXCEPTION 'cash register session % is approved and cannot be changed', OLD.id USING ERRCODE = 'check_violation';
    END IF;
    IF OLD.status <> 'open' AND NEW.status = 'open' THEN
        RAISE EXCEPTION 'cash register session % cannot be reopened', OLD.id USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END $$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS cash_register_session_guard ON cash_register_sessions;
CREATE TRIGGER cash_register_session_guard BEFORE UPDATE ON cash_register_sessions
    FOR EACH ROW EXECUTE FUNCTION cash_register_session_guard();
