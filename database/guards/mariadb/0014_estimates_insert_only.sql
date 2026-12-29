-- Anvil Books guard pack for MariaDB 11.8: issued estimates and their lines are insert-only.
-- An issued estimate is never changed or deleted: a changed offer is a new
-- estimate with a number of its own, which names the one it replaces. The
-- application keeps this rule itself (its models and
-- scripts/check-ledger-writes.php); these triggers repeat it in the database,
-- so a database tool or a stray query cannot change what was offered either.
-- Inserting is untouched, so the shared import and a backup restore (which only
-- insert) still work. The drafts, estimate_drafts and estimate_draft_lines,
-- may change and have no trigger.
--
-- What triggers cannot stop: TRUNCATE and DROP TABLE fire no trigger. They
-- need privileges an application's database user should not have.
--
-- Safe to run again: each trigger is dropped first if it exists.

DROP TRIGGER IF EXISTS estimates_no_update;
CREATE TRIGGER estimates_no_update BEFORE UPDATE ON estimates FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'estimates is insert-only: an issued estimate is never changed. A changed offer is a new estimate.';

DROP TRIGGER IF EXISTS estimates_no_delete;
CREATE TRIGGER estimates_no_delete BEFORE DELETE ON estimates FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'estimates is insert-only: an issued estimate is never deleted. A changed offer is a new estimate.';

DROP TRIGGER IF EXISTS estimate_lines_no_update;
CREATE TRIGGER estimate_lines_no_update BEFORE UPDATE ON estimate_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'estimate_lines is insert-only: a line of an issued estimate is never changed.';

DROP TRIGGER IF EXISTS estimate_lines_no_delete;
CREATE TRIGGER estimate_lines_no_delete BEFORE DELETE ON estimate_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'estimate_lines is insert-only: a line of an issued estimate is never deleted.';
