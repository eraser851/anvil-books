-- Anvil Books guard pack for MariaDB 11.8: the ledger is insert-only.
-- A posted entry and its lines are never changed or deleted; a mistake is
-- corrected by a new entry that reverses it. The application keeps this rule
-- itself (its models and scripts/check-ledger-writes.php); these triggers
-- repeat it in the database, so a database tool or a stray query cannot
-- change the ledger either. Inserting is untouched, so the shared import and
-- a backup restore (which only insert) still work.
--
-- What triggers cannot stop: TRUNCATE and DROP TABLE fire no trigger. They
-- need privileges an application's database user should not have.
--
-- Safe to run again: each trigger is dropped first if it exists.

DROP TRIGGER IF EXISTS ledger_entries_no_update;
CREATE TRIGGER ledger_entries_no_update BEFORE UPDATE ON ledger_entries FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger_entries is insert-only: a posted entry is never changed. Reverse it instead.';

DROP TRIGGER IF EXISTS ledger_entries_no_delete;
CREATE TRIGGER ledger_entries_no_delete BEFORE DELETE ON ledger_entries FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger_entries is insert-only: a posted entry is never deleted. Reverse it instead.';

DROP TRIGGER IF EXISTS ledger_lines_no_update;
CREATE TRIGGER ledger_lines_no_update BEFORE UPDATE ON ledger_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger_lines is insert-only: a posted line is never changed. Reverse its entry instead.';

DROP TRIGGER IF EXISTS ledger_lines_no_delete;
CREATE TRIGGER ledger_lines_no_delete BEFORE DELETE ON ledger_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger_lines is insert-only: a posted line is never deleted. Reverse its entry instead.';
