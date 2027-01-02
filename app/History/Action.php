<?php

namespace App\History;

/**
 * The kinds of line in the activity history, and the subject types they name.
 * The framework plan's section I lists what is recorded. The opening entry
 * is recorded as an entry posted (or reversed) of the kind "opening".
 */
final class Action
{
    // Subjects (activity_history.subject_type, at most 20 characters).

    public const SUBJECT_ENTRY = 'ledger_entry';

    public const SUBJECT_DRAFT = 'journal_draft';

    public const SUBJECT_LOCK = 'lock_change';

    // Actions (activity_history.action, at most 40 characters).

    /** An entry was posted (a journal entry, the opening entry, or a document's entry later). */
    public const ENTRY_POSTED = 'ledger_entry.posted';

    /** A reversal was posted. The subject is the new entry; the values name the one it reverses. */
    public const ENTRY_REVERSED = 'ledger_entry.reversed';

    public const DRAFT_CREATED = 'journal_draft.created';

    public const DRAFT_CHANGED = 'journal_draft.changed';

    public const DRAFT_DISCARDED = 'journal_draft.discarded';

    /** A draft was posted: it names its entry, and stays as the entry's source. */
    public const DRAFT_POSTED = 'journal_draft.posted';

    /** The books were closed through a month end. */
    public const BOOKS_CLOSED = 'lock.closed';

    /** A fiscal year was closed, after its checklist. */
    public const YEAR_CLOSED = 'lock.year_closed';

    /** The lock date was lowered, with a reason. */
    public const BOOKS_REOPENED = 'lock.reopened';

    public const SUBJECT_ACCOUNT = 'ledger_account';

    public const SUBJECT_CONTACT = 'contact';

    public const ACCOUNT_CREATED = 'ledger_account.created';

    /** An account's name, code, subtype, description, role or type changed; the values hold only what changed. */
    public const ACCOUNT_CHANGED = 'ledger_account.changed';

    public const ACCOUNT_RETIRED = 'ledger_account.retired';

    public const ACCOUNT_RESTORED = 'ledger_account.restored';

    /**
     * A chart was added in one go: the standard chart, the two role accounts
     * of an empty chart, or a CSV file. No subject; the accounts' own
     * "created" lines share its batch.
     */
    public const CHART_ADDED = 'chart.added';

    public const CONTACT_CREATED = 'contact.created';

    public const CONTACT_CHANGED = 'contact.changed';

    /** A contact became a customer because an invoice copied from an estimate of theirs was issued. The values name the invoice; its own line shares the batch. */
    public const CONTACT_BECAME_CUSTOMER = 'contact.became_customer';

    public const CONTACT_RETIRED = 'contact.retired';

    public const CONTACT_RESTORED = 'contact.restored';

    /** The whole ledger was checked from Settings › About. No subject; the values hold the result. */
    public const SUBJECT_LEDGER = 'ledger';

    public const LEDGER_CHECKED = 'ledger.checked';

    /** The stored documents and files were checked from Settings › About. No subject; the values hold the result (App\Checks\StoredCheckRecord). */
    public const SUBJECT_DOCUMENTS = 'documents';

    public const DOCUMENTS_CHECKED = 'documents.checked';

    // Invoicing's lists and settings (the invoicing plan's order step 6).

    /** A customer's terms, or any contact's exemption or exemption note, changed. The subject is the contact, who need not be a customer; the values hold only what changed. */
    public const CUSTOMER_CHANGED = 'customer.changed';

    public const SUBJECT_ITEM = 'item';

    public const ITEM_CREATED = 'item.created';

    /** An item's name, description, unit price, account or taxable choice changed; the values hold only what changed. */
    public const ITEM_CHANGED = 'item.changed';

    public const ITEM_RETIRED = 'item.retired';

    public const ITEM_RESTORED = 'item.restored';

    /** An item that no line named was deleted; the old values hold what it was. */
    public const ITEM_DELETED = 'item.deleted';

    public const SUBJECT_TAX_RATE = 'sales_tax_rate';

    public const TAX_RATE_ADDED = 'sales_tax_rate.added';

    public const TAX_RATE_CHANGED = 'sales_tax_rate.changed';

    /** A rate no invoice used was removed; the old values hold what it was. */
    public const TAX_RATE_REMOVED = 'sales_tax_rate.removed';

    public const SUBJECT_INVOICING = 'invoicing_settings';

    /** The install's invoicing defaults changed (terms, note, start date); the values hold only what changed. */
    public const INVOICING_SETTINGS_CHANGED = 'invoicing_settings.changed';

    public const SUBJECT_SEQUENCE = 'sequence';

    /** A document sequence's next number was set forward (the values hold the sequence and both numbers). */
    public const SEQUENCE_NEXT_SET = 'sequence.next_set';

    // Invoice drafts and issuing (the invoicing plan's order step 7).

    public const SUBJECT_INVOICE_DRAFT = 'invoice_draft';

    public const SUBJECT_INVOICE = 'invoice';

    public const INVOICE_DRAFT_CREATED = 'invoice_draft.created';

    public const INVOICE_DRAFT_CHANGED = 'invoice_draft.changed';

    /** A draft was discarded (deleted); the old values hold what it was. */
    public const INVOICE_DRAFT_DISCARDED = 'invoice_draft.discarded';

    /** An invoice was issued from a draft. The subject is the invoice; its entry's own line shares the batch. */
    public const INVOICE_ISSUED = 'invoice.issued';

    // Voids and credit notes (the invoicing plan's order step 8).

    public const SUBJECT_CREDIT_NOTE = 'credit_note';

    /** An invoice was voided. The subject is the invoice; the values hold the void, its reversal and what was released. The reversal's own line shares the batch. */
    public const INVOICE_VOIDED = 'invoice.voided';

    /** A credit note was issued against an invoice. The values hold its number, totals, entry and what it applied. Its entry's own line shares the batch. */
    public const CREDIT_NOTE_ISSUED = 'credit_note.issued';

    /** A credit note was voided. The subject is the credit note; the values hold the void, its reversal and what was released. */
    public const CREDIT_NOTE_VOIDED = 'credit_note.voided';

    // Payments, credit and refunds (the invoicing plan's order step 9).

    public const SUBJECT_CUSTOMER_PAYMENT = 'customer_payment';

    public const SUBJECT_CUSTOMER_REFUND = 'customer_refund';

    public const SUBJECT_CREDIT_APPLICATION = 'credit_application';

    /** A customer payment was recorded. The values hold its amount, account, entry, what it applied and what it kept as credit. Its entry's own line shares the batch. */
    public const PAYMENT_RECORDED = 'customer_payment.recorded';

    /** A customer's credit was applied to invoices ("Apply credit"). The values hold each application and the credit it was drawn from. Nothing posts. */
    public const CREDIT_APPLIED = 'credit_application.applied';

    /** A customer's credit was paid back. The values hold its amount, account, entry and the credit it drew from. Its entry's own line shares the batch. */
    public const REFUND_PAID = 'customer_refund.paid';

    /** A customer payment was voided. The values hold the void, its reversal and what was released. The reversal's own line shares the batch. */
    public const PAYMENT_VOIDED = 'customer_payment.voided';

    /** A refund was voided. The values hold the void and its reversal; the credit it drew from is the customer's again. */
    public const REFUND_VOIDED = 'customer_refund.voided';

    // Write-offs and carried-in items (the invoicing plan's order step 10).

    public const SUBJECT_WRITE_OFF = 'write_off';

    /** An invoice's open balance was written off. The values hold the invoice, the amount, the account, the reason, the entry and the application. Its entry's own line shares the batch. */
    public const WRITE_OFF_RECORDED = 'write_off.recorded';

    /** A write-off was undone (a void of it). The values hold the void, its reversal and the application released. The reversal's own line shares the batch. */
    public const WRITE_OFF_UNDONE = 'write_off.undone';

    /** A carried-in invoice was entered. The subject is the invoice; the values hold its old number, customer, dates and amount. Nothing posts. */
    public const CARRIED_IN_INVOICE_ADDED = 'invoice.carried_in';

    /** A carried-in credit was entered. The subject is the credit (a credit note of kind carried_in); the values hold its number, customer, date and amount. Nothing posts. */
    public const CARRIED_IN_CREDIT_ADDED = 'credit_note.carried_in';

    // Expenses (the expenses plan's order steps 7 to 9).

    /** A row of the expenses table, whatever its kind. */
    public const SUBJECT_EXPENSE = 'expense';

    /** An expense was recorded. The values hold its vendor, date, amount, accounts, lines and entry. Its entry's own line shares the batch, and so does the contact's when the expense made it a vendor. */
    public const EXPENSE_RECORDED = 'expense.recorded';

    /** A vendor refund was recorded. The values are as an expense's, with the expense it gives back when it names one. */
    public const VENDOR_REFUND_RECORDED = 'vendor_refund.recorded';

    /** A sales tax payment was recorded. The values are as an expense's, with the dates it covers. */
    public const SALES_TAX_PAYMENT_RECORDED = 'sales_tax_payment.recorded';

    /** An expense was voided. The values hold the void, its date and reason, and the reversal, whose own line shares the batch. */
    public const EXPENSE_VOIDED = 'expense.voided';

    public const VENDOR_REFUND_VOIDED = 'vendor_refund.voided';

    public const SALES_TAX_PAYMENT_VOIDED = 'sales_tax_payment.voided';

    public const SUBJECT_TRANSFER = 'transfer';

    /** A transfer was recorded. The values hold its date, accounts, amount, reference and entry, whose own line shares the batch. */
    public const TRANSFER_RECORDED = 'transfer.recorded';

    /** A transfer was voided. The values are as an expense's void. */
    public const TRANSFER_VOIDED = 'transfer.voided';

    /** A receipt was added to an expense, a transfer, a bill or a vendor's credit, which is the subject. The values hold the receipt, its name, kind, size and SHA-256; one given with the document's own form shares its batch. */
    public const RECEIPT_ATTACHED = 'receipt.attached';

    /** A receipt was taken off its document, which is the subject. The values hold the receipt, its name and the reason. */
    public const RECEIPT_REMOVED = 'receipt.removed';

    /** A vendor's default account or its payment terms changed. The subject is the contact; the values hold only what changed. */
    public const VENDOR_CHANGED = 'vendor.changed';

    // The bank's side (the bank import plan's order step 6).

    public const SUBJECT_BANK_START = 'bank_start';

    /** A bank start was given for an account. The values hold the account, the date, both balances, the last entry then, and what was outstanding. Nothing posts. */
    public const BANK_START_GIVEN = 'bank_start.given';

    /** A bank start was taken off. The values hold the account, the date and the reason. */
    public const BANK_START_TAKEN_OFF = 'bank_start.taken_off';

    // The bank's lines (the bank import plan's order step 7).

    public const SUBJECT_BANK_IMPORT = 'bank_import';

    /** A statement file, or typed lines, came in. The values hold the account, the format, the file's name, size and SHA-256, its dates, the bank's balance and the six counts, not the lines. Nothing posts. */
    public const BANK_IMPORTED = 'bank_import.brought_in';

    /** An import was taken off whole. The values hold the account, how many lines went with it and the reason. */
    public const BANK_IMPORT_TAKEN_OFF = 'bank_import.taken_off';

    /** Its id is the account's own (ledger_accounts). */
    public const SUBJECT_BANK_ACCOUNT = 'bank_account';

    /** What is kept about an account for reading its files changed: the last four of its number (never the digest beside them), its CSV columns, or which way its signs go. */
    public const BANK_ACCOUNT_REMEMBERED = 'bank_account.remembered';

    /** The number kept for an account was forgotten, so its next file is asked about again. The old value is its last four. */
    public const BANK_ACCOUNT_NUMBER_FORGOTTEN = 'bank_account.number_forgotten';

    // Matching (the bank import plan's order step 8).

    public const SUBJECT_BANK_MATCH = 'bank_match';

    /** Bank lines were matched. The values hold the account, how the match was made, the bank side's amount, the reason of lines in the books alone, and the ids of the bank lines, the money lines and the bank start's items. Nothing posts. */
    public const BANK_MATCHED = 'bank_match.made';

    /** A match was taken off. The values hold the account, how it had been made and the reason. */
    public const BANK_MATCH_TAKEN_OFF = 'bank_match.taken_off';

    // Deposits (the bank import plan's order step 9).

    public const SUBJECT_DEPOSIT = 'deposit';

    /** A deposit was recorded. The values hold its date, account, amount, the ids of the payments it holds, its other lines and its entry, whose own line shares the batch. */
    public const DEPOSIT_RECORDED = 'deposit.recorded';

    /** A deposit was voided. The values are as an expense's void. */
    public const DEPOSIT_VOIDED = 'deposit.voided';

    /** The bank took back a payment that had been deposited: a deposit's row of the kind "return". The values hold its date, account, amount, the payment, the deposit it had been in and its entry, whose own line shares the batch. */
    public const DEPOSIT_RETURNED = 'deposit.returned';

    // Bank rules (the bank import plan's order step 11).

    public const SUBJECT_BANK_RULE = 'bank_rule';

    /** A bank rule was made. The values hold what it says and its place in the order. Nothing posts, now or by it. */
    public const BANK_RULE_MADE = 'bank_rule.made';

    /** What a bank rule says was changed. The values hold the fields that changed. */
    public const BANK_RULE_CHANGED = 'bank_rule.changed';

    /** A bank rule was removed: it suggests nothing more. The old values hold what it said. */
    public const BANK_RULE_REMOVED = 'bank_rule.removed';

    /** The bank rules were put in another order: one line for the whole list, of no one rule. The values hold the rules' ids, first to last. */
    public const BANK_RULES_REORDERED = 'bank_rule.reordered';

    // Finished statements (the bank import plan's order step 12).

    public const SUBJECT_STATEMENT = 'reconciliation';

    /** A bank statement was finished. The values hold the account, the end date, the closing and the books' balance, what was outstanding and what straddled the end date with the count of each, how many bank lines there were, and the last entry and match then. Nothing posts. */
    public const STATEMENT_FINISHED = 'reconciliation.finished';

    /** The latest finished statement of an account was undone. The values hold the account, the end date and the reason. Its matches stay. */
    public const STATEMENT_UNDONE = 'reconciliation.undone';

    // Bills (the bills plan's order step 3).

    public const SUBJECT_PAYABLES = 'payables_settings';

    /** The payables start date changed; the values hold it before and after. */
    public const PAYABLES_SETTINGS_CHANGED = 'payables_settings.changed';

    // Bills themselves (the bills plan's order step 4).

    /** A row of vendor_bills, carried in or not. */
    public const SUBJECT_VENDOR_BILL = 'vendor_bill';

    /** A row of vendor_credits, carried in or not. */
    public const SUBJECT_VENDOR_CREDIT = 'vendor_credit';

    /** A bill was recorded. The values hold its vendor, number, dates, total, lines and entry, and the vendor's earlier bill with the same number when it was ticked as another. Its entry's own line shares the batch, and so does the contact's when the bill made it a vendor. */
    public const VENDOR_BILL_RECORDED = 'vendor_bill.recorded';

    /** A bill was voided. The values are as an expense's void. */
    public const VENDOR_BILL_VOIDED = 'vendor_bill.voided';

    /** A bill from before the payables start date was entered. The values hold its vendor, number, dates and amount. Nothing posts. */
    public const CARRIED_IN_BILL_ADDED = 'vendor_bill.carried_in';

    /** A vendor's credit from before the payables start date was entered. The values hold its vendor, number, date and amount. Nothing posts. */
    public const CARRIED_IN_VENDOR_CREDIT_ADDED = 'vendor_credit.carried_in';

    // What settles bills (the bills plan's order step 5).

    /** A vendor's credit was recorded. The values are as a bill's, with the bill it is for and what was applied to it at once. */
    public const VENDOR_CREDIT_RECORDED = 'vendor_credit.recorded';

    /** A vendor's credit was voided. The values are as a bill's void, with what the void took off which bill. */
    public const VENDOR_CREDIT_VOIDED = 'vendor_credit.voided';

    public const SUBJECT_BILL_PAYMENT = 'bill_payment';

    /** A payment of bills was recorded. The values hold its vendor, date, amount, account, method, reference and entry, what it was applied to and what was kept as a credit. */
    public const BILL_PAYMENT_RECORDED = 'bill_payment.recorded';

    /** A payment of bills was voided. The values are as a vendor credit's void. */
    public const BILL_PAYMENT_VOIDED = 'bill_payment.voided';

    /** A row of bill_applications: the first a form wrote, or the one that takes another off. */
    public const SUBJECT_BILL_APPLICATION = 'bill_application';

    /** What a vendor holds was used on its bills. The values hold the vendor, the date, and each use: the credit or payment, the bill and the amount. Nothing posts. */
    public const VENDOR_CREDIT_USED = 'bill_application.credit_used';

    /** Something applied to a bill was taken off again. The values hold the application, its bill and source, the amount, the date and the reason. Nothing posts. */
    public const BILL_APPLICATION_TAKEN_OFF = 'bill_application.taken_off';

    public const SUBJECT_VENDOR_CREDIT_REFUND = 'vendor_credit_refund';

    /** A vendor paid back what it held. The values hold the vendor, date, amount, account, method, reference and entry, and what it was drawn from. */
    public const VENDOR_CREDIT_REFUND_RECORDED = 'vendor_credit_refund.recorded';

    /** A refund of a vendor's credit was voided. The values are as an expense's void. */
    public const VENDOR_CREDIT_REFUND_VOIDED = 'vendor_credit_refund.voided';

    // Schedules (the recurring documents plan's order step 3).

    public const SUBJECT_SCHEDULE = 'schedule';

    /** A schedule was made. The values hold all of it, its lines too. Nothing posts. */
    public const SCHEDULE_CREATED = 'schedule.created';

    /** A schedule was changed; the values hold all of it before and after. */
    public const SCHEDULE_CHANGED = 'schedule.changed';

    /** A schedule was retired: nothing of it is due any more. */
    public const SCHEDULE_RETIRED = 'schedule.retired';

    /** A schedule's date was answered (order step 4). The values hold the date, the attempt, the answer, the document it names and why it was skipped. The document's own line is beside it. */
    public const SCHEDULE_DATE_ANSWERED = 'schedule.date_answered';

    // Estimates (the plan for 0.13, order steps 3 to 5).

    public const SUBJECT_ESTIMATE_DRAFT = 'estimate_draft';

    public const SUBJECT_ESTIMATE = 'estimate';

    public const ESTIMATE_DRAFT_CREATED = 'estimate_draft.created';

    public const ESTIMATE_DRAFT_CHANGED = 'estimate_draft.changed';

    /** A draft was discarded (deleted); the old values hold what it was. */
    public const ESTIMATE_DRAFT_DISCARDED = 'estimate_draft.discarded';

    /** An estimate was issued from a draft. The subject is the estimate. Nothing posts. */
    public const ESTIMATE_ISSUED = 'estimate.issued';

    /** An answer to an estimate was recorded: accepted, declined or withdrawn. The subject is the estimate. Nothing posts. */
    public const ESTIMATE_ANSWERED = 'estimate.answered';

    /** Lines of an estimate were copied to a new invoice draft. The subject is the estimate; the values hold the draft and the lines' numbers. The draft's own line is beside it. Nothing posts. */
    public const ESTIMATE_COPIED_TO_INVOICE = 'estimate.copied_to_invoice';

    // Passwords (the plan for 0.14, order step 3).

    public const SUBJECT_USER = 'user';

    /** Someone signed in changed their own password. The values hold whose it is and that their other browsers were signed out ("others"), never a password or a hash. */
    public const PASSWORD_CHANGED = 'password.changed';

    /** A forgotten password was reset, by nobody who was signed in. The values hold whose it is, how ("menu": the desktop app's menu item, "server": the command on a server, "computer": the command on a computer with the desktop app) and that every browser was signed out ("all"). */
    public const PASSWORD_RESET = 'password.reset';

    // The business's details (the plan for 0.14, order step 4).

    public const SUBJECT_BUSINESS = 'business';

    /** The business's name, address, phone or email changed (Settings › Branding). There is one business, so the subject has no id; the values hold only what changed, null where there was or is none. */
    public const BUSINESS_DETAILS_CHANGED = 'business.changed';
}
