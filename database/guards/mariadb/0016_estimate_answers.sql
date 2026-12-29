-- Anvil Books guard pack for MariaDB 11.8: the answers to estimates are insert-only, and are ones there are.
-- That an estimate was accepted, declined or withdrawn is never changed or
-- deleted: a later answer is a new row, and the one recorded last counts. The
-- application keeps this rule itself (its model and
-- scripts/check-ledger-writes.php); these triggers repeat it in the database,
-- so a database tool or a stray query cannot change what was recorded either.
-- Inserting is untouched, so the shared import and a backup restore (which only
-- insert) still work.
--
--   estimate_answers_answer_known        an answer is accepted, declined or withdrawn
--
-- That an answer is not dated before its estimate, and that a replaced
-- estimate takes none, needs a second table's row, which a CHECK cannot read:
-- the application refuses both, and php artisan anvil:documents:check looks.
--
-- What triggers cannot stop: TRUNCATE and DROP TABLE fire no trigger. They
-- need privileges an application's database user should not have.
--
-- Safe to run again: each trigger is dropped first if it exists, and the
-- constraint is added only when the table does not have one of that name yet
-- (read from information_schema). Adding it fails if a row already breaks it:
-- then the data is wrong, and the message says which constraint.

DROP TRIGGER IF EXISTS estimate_answers_no_update;
CREATE TRIGGER estimate_answers_no_update BEFORE UPDATE ON estimate_answers FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'estimate_answers is insert-only: an answer to an estimate is never changed. A later answer is a new row.';

DROP TRIGGER IF EXISTS estimate_answers_no_delete;
CREATE TRIGGER estimate_answers_no_delete BEFORE DELETE ON estimate_answers FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'estimate_answers is insert-only: an answer to an estimate is never deleted. A later answer is a new row.';

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'estimate_answers'
          AND CONSTRAINT_NAME = 'estimate_answers_answer_known' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE estimate_answers ADD CONSTRAINT estimate_answers_answer_known CHECK (answer IN (''accepted'', ''declined'', ''withdrawn''))',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;
