-- Rollback of 016_cash_register_review.sql. Register notifications are removed first (their kinds leave the list).
DROP TRIGGER IF EXISTS cash_register_session_guard ON cash_register_sessions;
DROP FUNCTION IF EXISTS cash_register_session_guard();
DROP TRIGGER IF EXISTS cash_register_closing_guard ON cash_register_closings;
DROP FUNCTION IF EXISTS cash_register_closing_guard();
DELETE FROM notifications WHERE kind IN ('register_closing', 'register_discrepancy', 'register_returned', 'register_overnight');
ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_kind_check;
ALTER TABLE notifications ADD CONSTRAINT notifications_kind_check CHECK (kind IN ('support_reply', 'support_ticket', 'approval_request', 'approval_decision'));
DELETE FROM schema_migrations WHERE filename = '016_cash_register_review.sql';
