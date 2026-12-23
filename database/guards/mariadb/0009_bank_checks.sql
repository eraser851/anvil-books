-- Anvil Books guard pack for MariaDB 11.8: the bank tables' CHECK constraints,
-- which the schema builder cannot write, so the portable migrations do not
-- hold them.
--
--   bank_start_items_line_or_old_item  an item is a money line or an old item with its date, never both
--   bank_start_items_amount_not_zero   an outstanding item is never zero
--   bank_imports_counts_add_up         the six counts are the file's lines
--   bank_imports_brings_in_a_line      an import that brings in nothing has no row
--   bank_lines_amount_not_zero         a bank line is never zero
--   bank_match_lines_one_of_three      a match's line is a bank line, a money line or a start's item, one of the three
--   bank_match_lines_amount_not_zero   a match's line is never zero
--   reconciliations_figures_agree      the closing balance is the books' balance less outstanding plus straddling
--   deposits_amount_above_zero         a deposit or a return is above zero
--   deposit_lines_amount_not_zero      a deposit's line is never zero (it may be below zero, as a fee is)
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
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_start_items'
          AND CONSTRAINT_NAME = 'bank_start_items_line_or_old_item' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE bank_start_items ADD CONSTRAINT bank_start_items_line_or_old_item CHECK ((ledger_line_id IS NOT NULL AND old_date IS NULL AND old_number IS NULL) OR (ledger_line_id IS NULL AND old_date IS NOT NULL))',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_start_items'
          AND CONSTRAINT_NAME = 'bank_start_items_amount_not_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE bank_start_items ADD CONSTRAINT bank_start_items_amount_not_zero CHECK (amount_minor <> 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_imports'
          AND CONSTRAINT_NAME = 'bank_imports_counts_add_up' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE bank_imports ADD CONSTRAINT bank_imports_counts_add_up CHECK (new_count + already_here_count + looks_alike_count + before_start_count + reconciled_count + left_out_count = file_lines)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_imports'
          AND CONSTRAINT_NAME = 'bank_imports_brings_in_a_line' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE bank_imports ADD CONSTRAINT bank_imports_brings_in_a_line CHECK (new_count > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_lines'
          AND CONSTRAINT_NAME = 'bank_lines_amount_not_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE bank_lines ADD CONSTRAINT bank_lines_amount_not_zero CHECK (amount_minor <> 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_match_lines'
          AND CONSTRAINT_NAME = 'bank_match_lines_one_of_three' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE bank_match_lines ADD CONSTRAINT bank_match_lines_one_of_three CHECK ((bank_line_id IS NOT NULL AND ledger_line_id IS NULL AND start_item_id IS NULL) OR (bank_line_id IS NULL AND ledger_line_id IS NOT NULL AND start_item_id IS NULL) OR (bank_line_id IS NULL AND ledger_line_id IS NULL AND start_item_id IS NOT NULL))',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_match_lines'
          AND CONSTRAINT_NAME = 'bank_match_lines_amount_not_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE bank_match_lines ADD CONSTRAINT bank_match_lines_amount_not_zero CHECK (amount_minor <> 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'reconciliations'
          AND CONSTRAINT_NAME = 'reconciliations_figures_agree' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE reconciliations ADD CONSTRAINT reconciliations_figures_agree CHECK (closing_minor = book_minor - outstanding_minor + straddling_minor)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'deposits'
          AND CONSTRAINT_NAME = 'deposits_amount_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE deposits ADD CONSTRAINT deposits_amount_above_zero CHECK (amount_minor > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'deposit_lines'
          AND CONSTRAINT_NAME = 'deposit_lines_amount_not_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE deposit_lines ADD CONSTRAINT deposit_lines_amount_not_zero CHECK (amount_minor <> 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = NULL;
