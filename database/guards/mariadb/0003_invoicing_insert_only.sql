-- Anvil Books guard pack for MariaDB 11.8: issued documents are insert-only.
-- An issued invoice or credit note and its lines, a payment, a refund, a
-- write-off, an application and a void are never changed or deleted: what
-- happens to a document later is a new row (a void, an application), and
-- its status is worked out from those rows. The application keeps this
-- rule itself (its models and scripts/check-ledger-writes.php); these
-- triggers repeat it in the database, so a database tool or a stray query
-- cannot change an issued document either. Inserting is untouched, so the
-- shared import and a backup restore (which only insert) still work.
--
-- What triggers cannot stop: TRUNCATE and DROP TABLE fire no trigger. They
-- need privileges an application's database user should not have.
--
-- Safe to run again: each trigger is dropped first if it exists.

DROP TRIGGER IF EXISTS invoices_no_update;
CREATE TRIGGER invoices_no_update BEFORE UPDATE ON invoices FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invoices is insert-only: an issued invoice is never changed. Void it instead.';

DROP TRIGGER IF EXISTS invoices_no_delete;
CREATE TRIGGER invoices_no_delete BEFORE DELETE ON invoices FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invoices is insert-only: an issued invoice is never deleted. Void it instead.';

DROP TRIGGER IF EXISTS invoice_lines_no_update;
CREATE TRIGGER invoice_lines_no_update BEFORE UPDATE ON invoice_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invoice_lines is insert-only: an issued invoice''s line is never changed. Void its invoice instead.';

DROP TRIGGER IF EXISTS invoice_lines_no_delete;
CREATE TRIGGER invoice_lines_no_delete BEFORE DELETE ON invoice_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invoice_lines is insert-only: an issued invoice''s line is never deleted. Void its invoice instead.';

DROP TRIGGER IF EXISTS credit_notes_no_update;
CREATE TRIGGER credit_notes_no_update BEFORE UPDATE ON credit_notes FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'credit_notes is insert-only: an issued credit note is never changed. Void it instead.';

DROP TRIGGER IF EXISTS credit_notes_no_delete;
CREATE TRIGGER credit_notes_no_delete BEFORE DELETE ON credit_notes FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'credit_notes is insert-only: an issued credit note is never deleted. Void it instead.';

DROP TRIGGER IF EXISTS credit_note_lines_no_update;
CREATE TRIGGER credit_note_lines_no_update BEFORE UPDATE ON credit_note_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'credit_note_lines is insert-only: an issued credit note''s line is never changed. Void its credit note instead.';

DROP TRIGGER IF EXISTS credit_note_lines_no_delete;
CREATE TRIGGER credit_note_lines_no_delete BEFORE DELETE ON credit_note_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'credit_note_lines is insert-only: an issued credit note''s line is never deleted. Void its credit note instead.';

DROP TRIGGER IF EXISTS customer_payments_no_update;
CREATE TRIGGER customer_payments_no_update BEFORE UPDATE ON customer_payments FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'customer_payments is insert-only: a recorded payment is never changed. Void it instead.';

DROP TRIGGER IF EXISTS customer_payments_no_delete;
CREATE TRIGGER customer_payments_no_delete BEFORE DELETE ON customer_payments FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'customer_payments is insert-only: a recorded payment is never deleted. Void it instead.';

DROP TRIGGER IF EXISTS customer_refunds_no_update;
CREATE TRIGGER customer_refunds_no_update BEFORE UPDATE ON customer_refunds FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'customer_refunds is insert-only: a recorded refund is never changed. Void it instead.';

DROP TRIGGER IF EXISTS customer_refunds_no_delete;
CREATE TRIGGER customer_refunds_no_delete BEFORE DELETE ON customer_refunds FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'customer_refunds is insert-only: a recorded refund is never deleted. Void it instead.';

DROP TRIGGER IF EXISTS write_offs_no_update;
CREATE TRIGGER write_offs_no_update BEFORE UPDATE ON write_offs FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'write_offs is insert-only: a write-off is never changed. Undo it with a void instead.';

DROP TRIGGER IF EXISTS write_offs_no_delete;
CREATE TRIGGER write_offs_no_delete BEFORE DELETE ON write_offs FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'write_offs is insert-only: a write-off is never deleted. Undo it with a void instead.';

DROP TRIGGER IF EXISTS applications_no_update;
CREATE TRIGGER applications_no_update BEFORE UPDATE ON applications FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'applications is insert-only: an application is never changed. Release it with a new row instead.';

DROP TRIGGER IF EXISTS applications_no_delete;
CREATE TRIGGER applications_no_delete BEFORE DELETE ON applications FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'applications is insert-only: an application is never deleted. Release it with a new row instead.';

DROP TRIGGER IF EXISTS voids_no_update;
CREATE TRIGGER voids_no_update BEFORE UPDATE ON voids FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'voids is insert-only: a void is never changed. A void stands as recorded.';

DROP TRIGGER IF EXISTS voids_no_delete;
CREATE TRIGGER voids_no_delete BEFORE DELETE ON voids FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'voids is insert-only: a void is never deleted. A void stands as recorded.';
