-- Rollback of 017_sale_void.sql. Refused while any void exists (it would lose what those rows mean).
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name = 'return_requests' AND column_name = 'kind')
       AND EXISTS (SELECT 1 FROM return_requests WHERE kind = 'void') THEN
        RAISE EXCEPTION 'return_requests has void rows: rollback refused';
    END IF;
END $$;
ALTER TABLE return_requests DROP CONSTRAINT IF EXISTS return_requests_void_no_refund;
ALTER TABLE return_requests DROP CONSTRAINT IF EXISTS return_requests_kind_check;
ALTER TABLE return_requests DROP COLUMN IF EXISTS kind;
