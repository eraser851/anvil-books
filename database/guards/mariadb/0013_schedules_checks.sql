-- Anvil Books guard pack for MariaDB 11.8: the schedules' CHECK constraints,
-- which the schema builder cannot write, so the portable migrations do not
-- hold them.
--
--   schedules_kind_known                         a schedule makes an invoice, a bill, an expense or a journal entry
--   schedules_contact_fits_kind                  an invoice and a bill have a contact, a journal entry none on its head, an expense may
--   schedules_paid_from_fits_kind                an expense has the account it is paid from, and no other kind has one, or a method
--   schedules_every_above_zero                   it comes every week or month, or every so many
--   schedules_unit_known                         weeks or months
--   schedules_last_date_not_before_first         a last date is not before the first
--   schedules_times_above_zero                   a number of times is at least one
--   schedules_one_end                            it ends on a last date or after a number of times, not both
--   schedules_version_above_zero                 versions start at 1
--   schedule_lines_amount_not_zero               a line's amount is empty or not zero
--   schedule_lines_quantity_above_zero           a line's quantity is empty or above zero
--   schedule_occurrences_answer_known            a date is answered made, linked or skipped
--   schedule_occurrences_attempt_above_zero      attempts start at 1
--   schedule_occurrences_document_unless_skipped a made or linked answer names a document, and a skipped one none
--   schedule_occurrences_document_type_known     the document is a bill, an expense, or the draft of an invoice or an entry
--
-- The application refuses each itself; these repeat it in the database.
-- Adding a constraint fails if a row already breaks it: then the data is
-- wrong, and the message says which constraint.
--
-- Safe to run again: each constraint is added only when the table does not
-- have one of that name yet (read from information_schema), through a
-- prepared statement, so no stored procedure or extra privilege is needed.

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedules'
          AND CONSTRAINT_NAME = 'schedules_kind_known' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedules ADD CONSTRAINT schedules_kind_known CHECK (kind IN (''invoice'', ''bill'', ''expense'', ''journal''))',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedules'
          AND CONSTRAINT_NAME = 'schedules_contact_fits_kind' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedules ADD CONSTRAINT schedules_contact_fits_kind CHECK ((kind IN (''invoice'', ''bill'') AND contact_id IS NOT NULL) OR (kind = ''journal'' AND contact_id IS NULL) OR kind = ''expense'')',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedules'
          AND CONSTRAINT_NAME = 'schedules_paid_from_fits_kind' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedules ADD CONSTRAINT schedules_paid_from_fits_kind CHECK ((kind = ''expense'' AND account_id IS NOT NULL) OR (kind <> ''expense'' AND account_id IS NULL AND method IS NULL))',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedules'
          AND CONSTRAINT_NAME = 'schedules_every_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedules ADD CONSTRAINT schedules_every_above_zero CHECK (every > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedules'
          AND CONSTRAINT_NAME = 'schedules_unit_known' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedules ADD CONSTRAINT schedules_unit_known CHECK (unit IN (''week'', ''month''))',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedules'
          AND CONSTRAINT_NAME = 'schedules_last_date_not_before_first' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedules ADD CONSTRAINT schedules_last_date_not_before_first CHECK (last_date IS NULL OR last_date >= first_date)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedules'
          AND CONSTRAINT_NAME = 'schedules_times_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedules ADD CONSTRAINT schedules_times_above_zero CHECK (times IS NULL OR times > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedules'
          AND CONSTRAINT_NAME = 'schedules_one_end' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedules ADD CONSTRAINT schedules_one_end CHECK (last_date IS NULL OR times IS NULL)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedules'
          AND CONSTRAINT_NAME = 'schedules_version_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedules ADD CONSTRAINT schedules_version_above_zero CHECK (version > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedule_lines'
          AND CONSTRAINT_NAME = 'schedule_lines_amount_not_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedule_lines ADD CONSTRAINT schedule_lines_amount_not_zero CHECK (amount_minor IS NULL OR amount_minor <> 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedule_lines'
          AND CONSTRAINT_NAME = 'schedule_lines_quantity_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedule_lines ADD CONSTRAINT schedule_lines_quantity_above_zero CHECK (quantity IS NULL OR quantity > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedule_occurrences'
          AND CONSTRAINT_NAME = 'schedule_occurrences_answer_known' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedule_occurrences ADD CONSTRAINT schedule_occurrences_answer_known CHECK (answer IN (''made'', ''linked'', ''skipped''))',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedule_occurrences'
          AND CONSTRAINT_NAME = 'schedule_occurrences_attempt_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedule_occurrences ADD CONSTRAINT schedule_occurrences_attempt_above_zero CHECK (attempt > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedule_occurrences'
          AND CONSTRAINT_NAME = 'schedule_occurrences_document_unless_skipped' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedule_occurrences ADD CONSTRAINT schedule_occurrences_document_unless_skipped CHECK ((answer = ''skipped'' AND document_type IS NULL AND document_id IS NULL) OR (answer <> ''skipped'' AND document_type IS NOT NULL AND document_id IS NOT NULL))',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'schedule_occurrences'
          AND CONSTRAINT_NAME = 'schedule_occurrences_document_type_known' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE schedule_occurrences ADD CONSTRAINT schedule_occurrences_document_type_known CHECK (document_type IS NULL OR document_type IN (''vendor_bill'', ''expense'', ''invoice_draft'', ''journal_draft''))',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = NULL;
