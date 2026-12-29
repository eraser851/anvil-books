-- Anvil Books guard pack for MariaDB 11.8: which lines of estimates were copied to invoice drafts is insert-only.
-- That a line was copied to a draft is never changed or deleted. Whether it
-- still counts as invoiced is worked out from the draft, its invoice and that
-- invoice's void, so a draft that is discarded, or an invoice that is voided,
-- changes nothing here. The application keeps this rule itself (its model and
-- scripts/check-ledger-writes.php); these triggers repeat it in the database,
-- so a database tool or a stray query cannot change what was recorded either.
-- Inserting is untouched, so the shared import and a backup restore (which only
-- insert) still work.
--
--   estimate_invoicings_place_above_zero  a line's place in the draft is 1 or more
--
-- That the draft is one there was needs a row that may be gone, and that a line
-- was not invoiced already needs three other tables, which a CHECK cannot read:
-- the application asks both, and php artisan anvil:documents:check looks.
--
-- What triggers cannot stop: TRUNCATE and DROP TABLE fire no trigger. They
-- need privileges an application's database user should not have.
--
-- Safe to run again: each trigger is dropped first if it exists, and the
-- constraint is added only when the table does not have one of that name yet
-- (read from information_schema). Adding it fails if a row already breaks it:
-- then the data is wrong, and the message says which constraint.

DROP TRIGGER IF EXISTS estimate_invoicings_no_update;
CREATE TRIGGER estimate_invoicings_no_update BEFORE UPDATE ON estimate_invoicings FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'estimate_invoicings is insert-only: that a line was copied to an invoice draft is never changed.';

DROP TRIGGER IF EXISTS estimate_invoicings_no_delete;
CREATE TRIGGER estimate_invoicings_no_delete BEFORE DELETE ON estimate_invoicings FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'estimate_invoicings is insert-only: that a line was copied to an invoice draft is never deleted.';

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'estimate_invoicings'
          AND CONSTRAINT_NAME = 'estimate_invoicings_place_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE estimate_invoicings ADD CONSTRAINT estimate_invoicings_place_above_zero CHECK (draft_line_no > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;
