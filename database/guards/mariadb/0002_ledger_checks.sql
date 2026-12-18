-- Anvil Books guard pack for MariaDB 11.8: two CHECK constraints the schema builder
-- cannot write, so the portable migrations do not hold them.
--
--   ledger_lines_amount_not_zero   a ledger line's amount is never zero
--   ledger_accounts_code_digits    an account's code is 3 to 6 digits
--
-- The application refuses both itself; these repeat it in the database.
-- Adding a constraint fails if a row already breaks it: then the data is
-- wrong, and the message says which constraint.
--
-- Safe to run again: each constraint is added only when the table does not
-- have one of that name yet (read from information_schema), through a
-- prepared statement, so no stored procedure or extra privilege is needed.

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'ledger_lines'
          AND CONSTRAINT_NAME = 'ledger_lines_amount_not_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE ledger_lines ADD CONSTRAINT ledger_lines_amount_not_zero CHECK (amount_minor <> 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'ledger_accounts'
          AND CONSTRAINT_NAME = 'ledger_accounts_code_digits' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE ledger_accounts ADD CONSTRAINT ledger_accounts_code_digits CHECK (code REGEXP ''^[0-9]{3,6}$'')',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = NULL;
