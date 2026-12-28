-- Anvil Books guard pack for MariaDB 11.8: the answers to schedules' dates are insert-only.
-- What was done about a due date (made, linked or skipped) is never changed or
-- deleted: a date whose document was voided, or whose draft was discarded, is
-- answered again by a new row with the next attempt. The application keeps this
-- rule itself (its model and scripts/check-ledger-writes.php); these triggers
-- repeat it in the database, so a database tool or a stray query cannot change
-- what was recorded either. Inserting is untouched, so the shared import and a
-- backup restore (which only insert) still work. The schedules themselves,
-- schedules and schedule_lines, may change and have no trigger.
--
-- What triggers cannot stop: TRUNCATE and DROP TABLE fire no trigger. They
-- need privileges an application's database user should not have.
--
-- Safe to run again: each trigger is dropped first if it exists.

DROP TRIGGER IF EXISTS schedule_occurrences_no_update;
CREATE TRIGGER schedule_occurrences_no_update BEFORE UPDATE ON schedule_occurrences FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'schedule_occurrences is insert-only: the answer to a due date is never changed. A new attempt is a new row.';

DROP TRIGGER IF EXISTS schedule_occurrences_no_delete;
CREATE TRIGGER schedule_occurrences_no_delete BEFORE DELETE ON schedule_occurrences FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'schedule_occurrences is insert-only: the answer to a due date is never deleted. A new attempt is a new row.';
