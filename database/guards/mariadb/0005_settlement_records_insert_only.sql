-- Anvil Books guard pack for MariaDB 11.8: the two settlement records added
-- with payments, credit and refunds are insert-only. An "Apply credit" form
-- (credit_applications) and the credit a refund drew from (refund_draws) are
-- never changed or deleted: a refund voided gives its draws back by its void,
-- a row of voids. The application keeps this rule itself (its models and
-- scripts/check-ledger-writes.php); these triggers repeat it in the database.
-- Inserting is untouched, so the shared import and a backup restore still
-- work. TRUNCATE and DROP TABLE fire no trigger.
--
-- Safe to run again: each trigger is dropped first if it exists.

DROP TRIGGER IF EXISTS credit_applications_no_update;
CREATE TRIGGER credit_applications_no_update BEFORE UPDATE ON credit_applications FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'credit_applications is insert-only: an Apply credit form is never changed.';

DROP TRIGGER IF EXISTS credit_applications_no_delete;
CREATE TRIGGER credit_applications_no_delete BEFORE DELETE ON credit_applications FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'credit_applications is insert-only: an Apply credit form is never deleted.';

DROP TRIGGER IF EXISTS refund_draws_no_update;
CREATE TRIGGER refund_draws_no_update BEFORE UPDATE ON refund_draws FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refund_draws is insert-only: what a refund drew from is never changed. Void the refund instead.';

DROP TRIGGER IF EXISTS refund_draws_no_delete;
CREATE TRIGGER refund_draws_no_delete BEFORE DELETE ON refund_draws FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refund_draws is insert-only: what a refund drew from is never deleted. Void the refund instead.';
