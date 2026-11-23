-- Reversible soft archive. Existing item codes, financial records and history are retained.
ALTER TABLE items DROP CONSTRAINT items_status_check;
ALTER TABLE items ADD CONSTRAINT items_status_check
    CHECK (status IN ('available', 'sold', 'in_transit', 'pending_inspection', 'archived'));
