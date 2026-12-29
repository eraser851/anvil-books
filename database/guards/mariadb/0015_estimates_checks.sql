-- Anvil Books guard pack for MariaDB 11.8: the estimates' CHECK constraints,
-- which the schema builder cannot write, so the portable migrations do not
-- hold them.
--
--   estimates_good_until_not_before_date a good-until date is not before the estimate's date
--   estimates_total_above_zero           an estimate is for more than nothing
--   estimates_total_is_subtotal_and_tax  the total is the subtotal and the tax
--   estimates_exempt_charges_no_tax      an exempt contact is shown no sales tax
--   estimates_tax_has_a_rate             sales tax is shown at a rate
--   estimate_lines_quantity_above_zero   a line's quantity is above zero
--   estimate_lines_amount_not_zero       a line's amount is not zero
--   estimate_drafts_version_above_zero   versions start at 1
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
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'estimates'
          AND CONSTRAINT_NAME = 'estimates_good_until_not_before_date' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE estimates ADD CONSTRAINT estimates_good_until_not_before_date CHECK (good_until IS NULL OR good_until >= estimate_date)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'estimates'
          AND CONSTRAINT_NAME = 'estimates_total_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE estimates ADD CONSTRAINT estimates_total_above_zero CHECK (total_minor > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'estimates'
          AND CONSTRAINT_NAME = 'estimates_total_is_subtotal_and_tax' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE estimates ADD CONSTRAINT estimates_total_is_subtotal_and_tax CHECK (total_minor = subtotal_minor + tax_minor)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'estimates'
          AND CONSTRAINT_NAME = 'estimates_exempt_charges_no_tax' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE estimates ADD CONSTRAINT estimates_exempt_charges_no_tax CHECK (tax_exempt = 0 OR tax_minor = 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'estimates'
          AND CONSTRAINT_NAME = 'estimates_tax_has_a_rate' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE estimates ADD CONSTRAINT estimates_tax_has_a_rate CHECK (tax_minor = 0 OR tax_rate_millionths IS NOT NULL)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'estimate_lines'
          AND CONSTRAINT_NAME = 'estimate_lines_quantity_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE estimate_lines ADD CONSTRAINT estimate_lines_quantity_above_zero CHECK (quantity > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'estimate_lines'
          AND CONSTRAINT_NAME = 'estimate_lines_amount_not_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE estimate_lines ADD CONSTRAINT estimate_lines_amount_not_zero CHECK (amount_minor <> 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'estimate_drafts'
          AND CONSTRAINT_NAME = 'estimate_drafts_version_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE estimate_drafts ADD CONSTRAINT estimate_drafts_version_above_zero CHECK (version > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;
