-- Manual rollback only, never run by migrate.php. Restore archived items through the app first.
-- The constraint deliberately refuses rollback while any archived item remains; no data is rewritten.
BEGIN;
ALTER TABLE items DROP CONSTRAINT items_status_check;
ALTER TABLE items ADD CONSTRAINT items_status_check
    CHECK (status IN ('available', 'sold', 'in_transit', 'pending_inspection'));
DELETE FROM schema_migrations WHERE filename = '010_inventory_archive.sql';
COMMIT;
