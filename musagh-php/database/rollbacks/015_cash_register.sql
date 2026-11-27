-- Rollback of 015_cash_register.sql. Removes register data: back it up first if any session was recorded.
ALTER TABLE shop_settings DROP COLUMN IF EXISTS require_open_register;
DROP INDEX IF EXISTS return_requests_register_session;
DROP INDEX IF EXISTS sales_register_session;
ALTER TABLE return_requests DROP COLUMN IF EXISTS register_session_id;
ALTER TABLE sales DROP COLUMN IF EXISTS register_session_id;
ALTER TABLE cash_register_sessions DROP CONSTRAINT IF EXISTS cash_register_sessions_current_closing_fk;
DROP TABLE IF EXISTS cash_register_closings;
DROP TABLE IF EXISTS cash_register_movements;
DROP TABLE IF EXISTS cash_register_sessions;
DELETE FROM schema_migrations WHERE filename = '015_cash_register.sql';
