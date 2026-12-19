-- Anvil Books guard pack for MariaDB 11.8: the invoicing tables' CHECK
-- constraints, which the schema builder cannot write, so the portable
-- migrations do not hold them.
--
--   sales_tax_rates_rate_range             a sales tax rate is from 1 to 999999 millionths (0.0001% to 99.9999%)
--   invoice_lines_amount_not_zero          an issued invoice's line is never zero
--   credit_note_lines_amount_not_zero      an issued credit note's line is never zero
--   customer_payments_amount_above_zero    a customer payment is above zero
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
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_tax_rates'
          AND CONSTRAINT_NAME = 'sales_tax_rates_rate_range' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE sales_tax_rates ADD CONSTRAINT sales_tax_rates_rate_range CHECK (rate_millionths BETWEEN 1 AND 999999)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'invoice_lines'
          AND CONSTRAINT_NAME = 'invoice_lines_amount_not_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_amount_not_zero CHECK (amount_minor <> 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_note_lines'
          AND CONSTRAINT_NAME = 'credit_note_lines_amount_not_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE credit_note_lines ADD CONSTRAINT credit_note_lines_amount_not_zero CHECK (amount_minor <> 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_payments'
          AND CONSTRAINT_NAME = 'customer_payments_amount_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE customer_payments ADD CONSTRAINT customer_payments_amount_above_zero CHECK (amount_minor > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = NULL;
