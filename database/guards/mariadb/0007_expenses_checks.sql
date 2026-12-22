-- Anvil Books guard pack for MariaDB 11.8: the expenses tables' CHECK
-- constraints, which the schema builder cannot write, so the portable
-- migrations do not hold them.
--
--   expenses_amount_above_zero       an expense, a vendor refund or a sales tax payment is above zero
--   expense_lines_amount_not_zero    a line is never zero (it may be below zero, as a discount is)
--   transfers_amount_above_zero      a transfer is above zero
--   transfers_accounts_differ        a transfer is between two different accounts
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
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses'
          AND CONSTRAINT_NAME = 'expenses_amount_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE expenses ADD CONSTRAINT expenses_amount_above_zero CHECK (amount_minor > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'expense_lines'
          AND CONSTRAINT_NAME = 'expense_lines_amount_not_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE expense_lines ADD CONSTRAINT expense_lines_amount_not_zero CHECK (amount_minor <> 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'transfers'
          AND CONSTRAINT_NAME = 'transfers_amount_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE transfers ADD CONSTRAINT transfers_amount_above_zero CHECK (amount_minor > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'transfers'
          AND CONSTRAINT_NAME = 'transfers_accounts_differ' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE transfers ADD CONSTRAINT transfers_accounts_differ CHECK (from_account_id <> to_account_id)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = NULL;
