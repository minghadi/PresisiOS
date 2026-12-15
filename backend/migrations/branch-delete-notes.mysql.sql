DROP TRIGGER IF EXISTS customer_notes_no_delete;
CREATE TRIGGER customer_notes_no_delete BEFORE DELETE ON customer_note_changes FOR EACH ROW BEGIN IF NOT EXISTS(SELECT 1 FROM customers c JOIN branches b ON b.id=c.branch_id WHERE c.id=OLD.customer_id AND b.deleted_at LIKE 'purging:%') THEN SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT='Log catatan tidak dapat diubah atau dihapus'; END IF; END;
