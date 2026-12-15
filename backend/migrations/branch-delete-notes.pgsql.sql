CREATE OR REPLACE FUNCTION reject_customer_note_change() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP='DELETE' AND EXISTS(SELECT 1 FROM customers c JOIN branches b ON b.id=c.branch_id WHERE c.id=OLD.customer_id AND b.deleted_at LIKE 'purging:%') THEN RETURN OLD; END IF;
    RAISE EXCEPTION 'Log catatan tidak dapat diubah atau dihapus' USING ERRCODE = '23000';
END;
$$;
