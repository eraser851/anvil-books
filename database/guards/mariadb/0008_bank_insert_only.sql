-- Anvil Books guard pack for MariaDB 11.8: the bank's side of the books is insert-only.
-- A bank start with its items, an import with its bank lines, a match with its
-- lines, a finished statement, a deposit with its lines, and the row that takes
-- any of them off are never changed or deleted: what happens to one later is a
-- new row, and whether it stands is worked out from those rows. The
-- application keeps this rule itself (its models and
-- scripts/check-ledger-writes.php); these triggers repeat it in the database,
-- so a database tool or a stray query cannot change what the bank said either.
-- Inserting is untouched, so the shared import and a backup restore (which only
-- insert) still work. The settings, bank_accounts and bank_rules, may change
-- and have no trigger.
--
-- What triggers cannot stop: TRUNCATE and DROP TABLE fire no trigger. They
-- need privileges an application's database user should not have.
--
-- Safe to run again: each trigger is dropped first if it exists.

DROP TRIGGER IF EXISTS bank_starts_no_update;
CREATE TRIGGER bank_starts_no_update BEFORE UPDATE ON bank_starts FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_starts is insert-only: a bank start is never changed. Take it off with a new row instead.';

DROP TRIGGER IF EXISTS bank_starts_no_delete;
CREATE TRIGGER bank_starts_no_delete BEFORE DELETE ON bank_starts FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_starts is insert-only: a bank start is never deleted. Take it off with a new row instead.';

DROP TRIGGER IF EXISTS bank_start_items_no_update;
CREATE TRIGGER bank_start_items_no_update BEFORE UPDATE ON bank_start_items FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_start_items is insert-only: a bank start''s item is never changed. Take its start off with a new row instead.';

DROP TRIGGER IF EXISTS bank_start_items_no_delete;
CREATE TRIGGER bank_start_items_no_delete BEFORE DELETE ON bank_start_items FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_start_items is insert-only: a bank start''s item is never deleted. Take its start off with a new row instead.';

DROP TRIGGER IF EXISTS bank_start_removals_no_update;
CREATE TRIGGER bank_start_removals_no_update BEFORE UPDATE ON bank_start_removals FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_start_removals is insert-only: a bank start''s removal is never changed. It stands as recorded.';

DROP TRIGGER IF EXISTS bank_start_removals_no_delete;
CREATE TRIGGER bank_start_removals_no_delete BEFORE DELETE ON bank_start_removals FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_start_removals is insert-only: a bank start''s removal is never deleted. It stands as recorded.';

DROP TRIGGER IF EXISTS bank_imports_no_update;
CREATE TRIGGER bank_imports_no_update BEFORE UPDATE ON bank_imports FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_imports is insert-only: an import is never changed. Take it off with a new row instead.';

DROP TRIGGER IF EXISTS bank_imports_no_delete;
CREATE TRIGGER bank_imports_no_delete BEFORE DELETE ON bank_imports FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_imports is insert-only: an import is never deleted. Take it off with a new row instead.';

DROP TRIGGER IF EXISTS bank_import_removals_no_update;
CREATE TRIGGER bank_import_removals_no_update BEFORE UPDATE ON bank_import_removals FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_import_removals is insert-only: an import''s removal is never changed. It stands as recorded.';

DROP TRIGGER IF EXISTS bank_import_removals_no_delete;
CREATE TRIGGER bank_import_removals_no_delete BEFORE DELETE ON bank_import_removals FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_import_removals is insert-only: an import''s removal is never deleted. It stands as recorded.';

DROP TRIGGER IF EXISTS bank_lines_no_update;
CREATE TRIGGER bank_lines_no_update BEFORE UPDATE ON bank_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_lines is insert-only: a bank line is never changed. Take its import off with a new row instead.';

DROP TRIGGER IF EXISTS bank_lines_no_delete;
CREATE TRIGGER bank_lines_no_delete BEFORE DELETE ON bank_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_lines is insert-only: a bank line is never deleted. Take its import off with a new row instead.';

DROP TRIGGER IF EXISTS bank_matches_no_update;
CREATE TRIGGER bank_matches_no_update BEFORE UPDATE ON bank_matches FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_matches is insert-only: a match is never changed. Take it off with a new row instead.';

DROP TRIGGER IF EXISTS bank_matches_no_delete;
CREATE TRIGGER bank_matches_no_delete BEFORE DELETE ON bank_matches FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_matches is insert-only: a match is never deleted. Take it off with a new row instead.';

DROP TRIGGER IF EXISTS bank_match_lines_no_update;
CREATE TRIGGER bank_match_lines_no_update BEFORE UPDATE ON bank_match_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_match_lines is insert-only: a match''s line is never changed. Take its match off with a new row instead.';

DROP TRIGGER IF EXISTS bank_match_lines_no_delete;
CREATE TRIGGER bank_match_lines_no_delete BEFORE DELETE ON bank_match_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_match_lines is insert-only: a match''s line is never deleted. Take its match off with a new row instead.';

DROP TRIGGER IF EXISTS bank_match_removals_no_update;
CREATE TRIGGER bank_match_removals_no_update BEFORE UPDATE ON bank_match_removals FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_match_removals is insert-only: a match''s removal is never changed. It stands as recorded.';

DROP TRIGGER IF EXISTS bank_match_removals_no_delete;
CREATE TRIGGER bank_match_removals_no_delete BEFORE DELETE ON bank_match_removals FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bank_match_removals is insert-only: a match''s removal is never deleted. It stands as recorded.';

DROP TRIGGER IF EXISTS reconciliations_no_update;
CREATE TRIGGER reconciliations_no_update BEFORE UPDATE ON reconciliations FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'reconciliations is insert-only: a finished statement is never changed. Undo it with a new row instead.';

DROP TRIGGER IF EXISTS reconciliations_no_delete;
CREATE TRIGGER reconciliations_no_delete BEFORE DELETE ON reconciliations FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'reconciliations is insert-only: a finished statement is never deleted. Undo it with a new row instead.';

DROP TRIGGER IF EXISTS reconciliation_undos_no_update;
CREATE TRIGGER reconciliation_undos_no_update BEFORE UPDATE ON reconciliation_undos FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'reconciliation_undos is insert-only: a statement''s undo is never changed. It stands as recorded.';

DROP TRIGGER IF EXISTS reconciliation_undos_no_delete;
CREATE TRIGGER reconciliation_undos_no_delete BEFORE DELETE ON reconciliation_undos FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'reconciliation_undos is insert-only: a statement''s undo is never deleted. It stands as recorded.';

DROP TRIGGER IF EXISTS deposits_no_update;
CREATE TRIGGER deposits_no_update BEFORE UPDATE ON deposits FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'deposits is insert-only: a recorded deposit is never changed. Void it instead.';

DROP TRIGGER IF EXISTS deposits_no_delete;
CREATE TRIGGER deposits_no_delete BEFORE DELETE ON deposits FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'deposits is insert-only: a recorded deposit is never deleted. Void it instead.';

DROP TRIGGER IF EXISTS deposit_lines_no_update;
CREATE TRIGGER deposit_lines_no_update BEFORE UPDATE ON deposit_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'deposit_lines is insert-only: a recorded deposit''s line is never changed. Void its deposit instead.';

DROP TRIGGER IF EXISTS deposit_lines_no_delete;
CREATE TRIGGER deposit_lines_no_delete BEFORE DELETE ON deposit_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'deposit_lines is insert-only: a recorded deposit''s line is never deleted. Void its deposit instead.';
