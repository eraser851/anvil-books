-- Anvil Books guard pack for MariaDB 11.8: the bills tables' CHECK constraints,
-- which the schema builder cannot write, so the portable migrations do not
-- hold them.
--
--   vendor_bills_total_above_zero            a bill is above zero
--   vendor_bills_entry_unless_carried_in     a bill has an entry, and a carried-in one has none
--   vendor_bill_lines_amount_not_zero        a bill's line is never zero (it may be below zero, as a discount is)
--   vendor_credits_total_above_zero          a vendor credit is above zero
--   vendor_credits_entry_unless_carried_in   a vendor credit has an entry, and a carried-in one has none
--   vendor_credit_lines_amount_not_zero      a vendor credit's line is never zero
--   bill_payments_amount_above_zero          a bill payment is above zero
--   bill_applications_sign_agrees            an application is above zero, and a release of one below zero
--   vendor_credit_refunds_amount_above_zero  a vendor's refund of its credit is above zero
--   vendor_credit_draws_amount_above_zero    what a refund drew from a credit is above zero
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
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vendor_bills'
          AND CONSTRAINT_NAME = 'vendor_bills_total_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE vendor_bills ADD CONSTRAINT vendor_bills_total_above_zero CHECK (total_minor > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vendor_bills'
          AND CONSTRAINT_NAME = 'vendor_bills_entry_unless_carried_in' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE vendor_bills ADD CONSTRAINT vendor_bills_entry_unless_carried_in CHECK ((kind = ''carried_in'' AND entry_id IS NULL) OR (kind <> ''carried_in'' AND entry_id IS NOT NULL))',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vendor_bill_lines'
          AND CONSTRAINT_NAME = 'vendor_bill_lines_amount_not_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE vendor_bill_lines ADD CONSTRAINT vendor_bill_lines_amount_not_zero CHECK (amount_minor <> 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vendor_credits'
          AND CONSTRAINT_NAME = 'vendor_credits_total_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE vendor_credits ADD CONSTRAINT vendor_credits_total_above_zero CHECK (total_minor > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vendor_credits'
          AND CONSTRAINT_NAME = 'vendor_credits_entry_unless_carried_in' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE vendor_credits ADD CONSTRAINT vendor_credits_entry_unless_carried_in CHECK ((kind = ''carried_in'' AND entry_id IS NULL) OR (kind <> ''carried_in'' AND entry_id IS NOT NULL))',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vendor_credit_lines'
          AND CONSTRAINT_NAME = 'vendor_credit_lines_amount_not_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE vendor_credit_lines ADD CONSTRAINT vendor_credit_lines_amount_not_zero CHECK (amount_minor <> 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bill_payments'
          AND CONSTRAINT_NAME = 'bill_payments_amount_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE bill_payments ADD CONSTRAINT bill_payments_amount_above_zero CHECK (amount_minor > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bill_applications'
          AND CONSTRAINT_NAME = 'bill_applications_sign_agrees' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE bill_applications ADD CONSTRAINT bill_applications_sign_agrees CHECK ((releases_application_id IS NULL AND amount_minor > 0) OR (releases_application_id IS NOT NULL AND amount_minor < 0))',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vendor_credit_refunds'
          AND CONSTRAINT_NAME = 'vendor_credit_refunds_amount_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE vendor_credit_refunds ADD CONSTRAINT vendor_credit_refunds_amount_above_zero CHECK (amount_minor > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'vendor_credit_draws'
          AND CONSTRAINT_NAME = 'vendor_credit_draws_amount_above_zero' AND CONSTRAINT_TYPE = 'CHECK') = 0,
    'ALTER TABLE vendor_credit_draws ADD CONSTRAINT vendor_credit_draws_amount_above_zero CHECK (amount_minor > 0)',
    'DO 0');
PREPARE anvil_guard_statement FROM @anvil_guard_sql;
EXECUTE anvil_guard_statement;
DEALLOCATE PREPARE anvil_guard_statement;

SET @anvil_guard_sql = NULL;
