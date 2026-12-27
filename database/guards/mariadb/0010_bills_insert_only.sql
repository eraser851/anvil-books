-- Anvil Books guard pack for MariaDB 11.8: vendor bills are insert-only.
-- A recorded bill or vendor credit with its lines, a bill payment, what it
-- settled, a vendor's refund of its credit and what that drew from are never
-- changed or deleted: a void, a release or a correction is a new row, and what
-- is owed is worked out from those rows. The application keeps this rule
-- itself (its models and scripts/check-ledger-writes.php); these triggers
-- repeat it in the database, so a database tool or a stray query cannot change
-- what was recorded either. Inserting is untouched, so the shared import and a
-- backup restore (which only insert) still work. The setting,
-- payables_settings, may change and has no trigger.
--
-- What triggers cannot stop: TRUNCATE and DROP TABLE fire no trigger. They
-- need privileges an application's database user should not have.
--
-- Safe to run again: each trigger is dropped first if it exists.

DROP TRIGGER IF EXISTS vendor_bills_no_update;
CREATE TRIGGER vendor_bills_no_update BEFORE UPDATE ON vendor_bills FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_bills is insert-only: a recorded bill is never changed. Void it instead.';

DROP TRIGGER IF EXISTS vendor_bills_no_delete;
CREATE TRIGGER vendor_bills_no_delete BEFORE DELETE ON vendor_bills FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_bills is insert-only: a recorded bill is never deleted. Void it instead.';

DROP TRIGGER IF EXISTS vendor_bill_lines_no_update;
CREATE TRIGGER vendor_bill_lines_no_update BEFORE UPDATE ON vendor_bill_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_bill_lines is insert-only: a recorded bill''s line is never changed. Void its bill instead.';

DROP TRIGGER IF EXISTS vendor_bill_lines_no_delete;
CREATE TRIGGER vendor_bill_lines_no_delete BEFORE DELETE ON vendor_bill_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_bill_lines is insert-only: a recorded bill''s line is never deleted. Void its bill instead.';

DROP TRIGGER IF EXISTS vendor_credits_no_update;
CREATE TRIGGER vendor_credits_no_update BEFORE UPDATE ON vendor_credits FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_credits is insert-only: a recorded vendor credit is never changed. Void it instead.';

DROP TRIGGER IF EXISTS vendor_credits_no_delete;
CREATE TRIGGER vendor_credits_no_delete BEFORE DELETE ON vendor_credits FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_credits is insert-only: a recorded vendor credit is never deleted. Void it instead.';

DROP TRIGGER IF EXISTS vendor_credit_lines_no_update;
CREATE TRIGGER vendor_credit_lines_no_update BEFORE UPDATE ON vendor_credit_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_credit_lines is insert-only: a recorded vendor credit''s line is never changed. Void its credit instead.';

DROP TRIGGER IF EXISTS vendor_credit_lines_no_delete;
CREATE TRIGGER vendor_credit_lines_no_delete BEFORE DELETE ON vendor_credit_lines FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_credit_lines is insert-only: a recorded vendor credit''s line is never deleted. Void its credit instead.';

DROP TRIGGER IF EXISTS bill_payments_no_update;
CREATE TRIGGER bill_payments_no_update BEFORE UPDATE ON bill_payments FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bill_payments is insert-only: a recorded bill payment is never changed. Void it instead.';

DROP TRIGGER IF EXISTS bill_payments_no_delete;
CREATE TRIGGER bill_payments_no_delete BEFORE DELETE ON bill_payments FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bill_payments is insert-only: a recorded bill payment is never deleted. Void it instead.';

DROP TRIGGER IF EXISTS bill_applications_no_update;
CREATE TRIGGER bill_applications_no_update BEFORE UPDATE ON bill_applications FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bill_applications is insert-only: an application is never changed. Release it with a new row instead.';

DROP TRIGGER IF EXISTS bill_applications_no_delete;
CREATE TRIGGER bill_applications_no_delete BEFORE DELETE ON bill_applications FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bill_applications is insert-only: an application is never deleted. Release it with a new row instead.';

DROP TRIGGER IF EXISTS vendor_credit_refunds_no_update;
CREATE TRIGGER vendor_credit_refunds_no_update BEFORE UPDATE ON vendor_credit_refunds FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_credit_refunds is insert-only: a recorded refund is never changed. Void it instead.';

DROP TRIGGER IF EXISTS vendor_credit_refunds_no_delete;
CREATE TRIGGER vendor_credit_refunds_no_delete BEFORE DELETE ON vendor_credit_refunds FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_credit_refunds is insert-only: a recorded refund is never deleted. Void it instead.';

DROP TRIGGER IF EXISTS vendor_credit_draws_no_update;
CREATE TRIGGER vendor_credit_draws_no_update BEFORE UPDATE ON vendor_credit_draws FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_credit_draws is insert-only: what a refund drew from is never changed. Void its refund instead.';

DROP TRIGGER IF EXISTS vendor_credit_draws_no_delete;
CREATE TRIGGER vendor_credit_draws_no_delete BEFORE DELETE ON vendor_credit_draws FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_credit_draws is insert-only: what a refund drew from is never deleted. Void its refund instead.';
