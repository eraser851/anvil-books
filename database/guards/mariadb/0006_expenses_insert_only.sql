-- Anvil Books guard pack for MariaDB 11.8: recorded expenses are insert-only.
-- An expense, a vendor refund or a sales tax payment and its lines, a
-- transfer, a receipt and a receipt's removal are never changed or deleted:
-- what happens to one later is a new row (a void, a removal), and its status
-- is worked out from those rows. The application keeps this rule itself (its
-- models and scripts/check-ledger-writes.php); these triggers repeat it in
-- the database, so a database tool or a stray query cannot change a recorded
-- expense either. Inserting is untouched, so the shared import and a backup
-- restore (which only insert) still work.
--
-- What triggers cannot stop: TRUNCATE and DROP TABLE fire no trigger. They
-- need privileges an application's database user should not have.
--
-- Safe to run again: each trigger is dropped first if it exists.

DROP TRIGGER IF EXISTS expenses_no_update;
CREATE TRIGGER expenses_no_update BEFORE UPDATE ON expenses FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'expenses is insert-only: a recorded expense is never changed. Void it instead.';

DROP TRIGGER IF EXISTS expenses_no_delete;
CREATE TRIGGER expenses_no_delete BEFORE DELETE ON expenses FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'expenses is insert-only: a recorded expense is never deleted. Void it instead.';

DROP TRIGGER IF EXISTS expense_lines_no_update;
CREATE TRIGGER expense_lines_no_update BEFORE UPDATE ON expense_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'expense_lines is insert-only: a recorded expense''s line is never changed. Void its expense instead.';

DROP TRIGGER IF EXISTS expense_lines_no_delete;
CREATE TRIGGER expense_lines_no_delete BEFORE DELETE ON expense_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'expense_lines is insert-only: a recorded expense''s line is never deleted. Void its expense instead.';

DROP TRIGGER IF EXISTS transfers_no_update;
CREATE TRIGGER transfers_no_update BEFORE UPDATE ON transfers FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'transfers is insert-only: a recorded transfer is never changed. Void it instead.';

DROP TRIGGER IF EXISTS transfers_no_delete;
CREATE TRIGGER transfers_no_delete BEFORE DELETE ON transfers FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'transfers is insert-only: a recorded transfer is never deleted. Void it instead.';

DROP TRIGGER IF EXISTS receipts_no_update;
CREATE TRIGGER receipts_no_update BEFORE UPDATE ON receipts FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'receipts is insert-only: an attached receipt is never changed. Remove it with a new row instead.';

DROP TRIGGER IF EXISTS receipts_no_delete;
CREATE TRIGGER receipts_no_delete BEFORE DELETE ON receipts FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'receipts is insert-only: an attached receipt is never deleted. Remove it with a new row instead.';

DROP TRIGGER IF EXISTS receipt_removals_no_update;
CREATE TRIGGER receipt_removals_no_update BEFORE UPDATE ON receipt_removals FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'receipt_removals is insert-only: a receipt''s removal is never changed. It stands as recorded.';

DROP TRIGGER IF EXISTS receipt_removals_no_delete;
CREATE TRIGGER receipt_removals_no_delete BEFORE DELETE ON receipt_removals FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'receipt_removals is insert-only: a receipt''s removal is never deleted. It stands as recorded.';
