<?php

namespace App\Ledger;

/**
 * The names of the ledger's refusals, each with a plain sentence. The first
 * thirteen are the fixture's (tests/Support/LarkspurYear/year.json,
 * conventions.refusal_reasons): the plan's section E and F refusals and the
 * contact rule adopted on December 18, 2026. The rest were added where the
 * plan and the fixture are silent (see docs/databases.md, "What posts").
 * A check may give a more specific sentence than the one here.
 */
final class Reasons
{
    // The fixture's names.

    public const FEWER_THAN_TWO_LINES = 'fewer_than_two_lines';

    public const ZERO_AMOUNT = 'zero_amount';

    public const UNBALANCED = 'unbalanced';

    public const UNKNOWN_ACCOUNT = 'unknown_account';

    public const RETIRED_ACCOUNT = 'retired_account';

    public const BEFORE_BOOKS_START = 'before_books_start';

    public const DATE_IN_CLOSED_BOOKS = 'date_in_closed_books';

    public const REVERSAL_BEFORE_ORIGINAL = 'reversal_before_original';

    public const ALREADY_REVERSED = 'already_reversed';

    public const OPENING_ENTRY_LOCKED = 'opening_entry_locked';

    public const NOT_A_MONTH_END = 'not_a_month_end';

    public const REASON_REQUIRED = 'reason_required';

    public const CONTACT_REQUIRED = 'contact_required';

    // Added here, where the plan and the fixture say nothing.

    /** A line names a contact that does not exist. */
    public const UNKNOWN_CONTACT = 'unknown_contact';

    /** A close or a year close would not move the lock date later. */
    public const NOT_LATER_THAN_LOCK = 'not_later_than_lock';

    /** A reopen would not move the lock date earlier. */
    public const NOT_EARLIER_THAN_LOCK = 'not_earlier_than_lock';

    /** A close or a year close through a date after today. */
    public const PERIOD_NOT_ENDED = 'period_not_ended';

    /** A plain close through a fiscal year's last day: the year close, with its checklist, does that. */
    public const YEAR_END_NEEDS_YEAR_CLOSE = 'year_end_needs_year_close';

    /** A year close whose checklist does not pass. */
    public const CHECKLIST_FAILED = 'checklist_failed';

    /** A posted draft cannot be changed or discarded. */
    public const DRAFT_POSTED = 'draft_posted';

    /** A draft was changed elsewhere (another tab) since it was read. */
    public const DRAFT_CHANGED_ELSEWHERE = 'draft_changed_elsewhere';

    /** A draft has no date, so it cannot post. */
    public const DATE_REQUIRED = 'date_required';

    // The chart, contacts, opening balances and CSV files (order steps 8 and 9), worded as the mockups word them.

    /** An account's code is not 3 to 6 digits. */
    public const CODE_INVALID = 'code_invalid';

    /** Another account has the code. */
    public const CODE_USED = 'code_used';

    /** A chart file gives the same code on two rows. */
    public const CODE_REPEATED = 'code_repeated';

    /** An account or a contact has no name. */
    public const NAME_REQUIRED = 'name_required';

    /** A field is longer than its column holds. */
    public const TOO_LONG = 'too_long';

    /** Not one of the five types. */
    public const UNKNOWN_TYPE = 'unknown_type';

    /** Not one of the fixed subtypes. */
    public const UNKNOWN_SUBTYPE = 'unknown_subtype';

    /** The subtype belongs to another type. */
    public const SUBTYPE_MISMATCH = 'subtype_mismatch';

    /** The type (or whether it counts down) of an account with lines cannot change. */
    public const TYPE_FIXED = 'type_fixed';

    /** Not one of the fixed roles. */
    public const UNKNOWN_ROLE = 'unknown_role';

    /** The role needs an account of another type. */
    public const ROLE_TYPE_MISMATCH = 'role_type_mismatch';

    /** In a chart file: another account holds the role, or two rows give it. */
    public const ROLE_TAKEN = 'role_taken';

    /** A role is moved to another account, never just taken away. */
    public const ROLE_CANNOT_BE_DROPPED = 'role_cannot_be_dropped';

    /** Receivables or payables may move only to an account with no lines. */
    public const ROLE_NEEDS_UNUSED_ACCOUNT = 'role_needs_unused_account';

    /** An account with a balance cannot be retired. */
    public const RETIRE_WITH_BALANCE = 'retire_with_balance';

    /** An account that holds a role cannot be retired. */
    public const RETIRE_ROLE_HELD = 'retire_role_held';

    /** The standard chart or the two role accounts are added only to an empty chart. */
    public const CHART_NOT_EMPTY = 'chart_not_empty';

    /** A contact is neither a customer nor a vendor. Contacts has not refused that since 0.13, when a contact may be asked for an estimate first; the name stays for the pages that still place it. */
    public const CUSTOMER_OR_VENDOR = 'customer_or_vendor';

    /** A file cannot be read as the CSV asked for. */
    public const FILE_UNREADABLE = 'file_unreadable';

    /** A date that is not a date. */
    public const DATE_INVALID = 'date_invalid';

    /** A yes-or-no cell in a file that is neither. */
    public const NOT_YES_OR_NO = 'not_yes_or_no';

    /** An amount in a file that cannot be read, or is below zero. */
    public const AMOUNT_INVALID = 'amount_invalid';

    /** A row gives both a debit and a credit. */
    public const DEBIT_AND_CREDIT = 'debit_and_credit';

    /** A name in a file matches more than one account. */
    public const ACCOUNT_AMBIGUOUS = 'account_ambiguous';

    /** A name in a file matches more than one contact. */
    public const CONTACT_AMBIGUOUS = 'contact_ambiguous';

    /** An opening entry stands already: it is corrected, not entered twice. */
    public const OPENING_ENTRY_EXISTS = 'opening_entry_exists';

    /** There is no opening entry to correct. */
    public const NO_OPENING_ENTRY = 'no_opening_entry';

    /** The start date would fall after an entry already posted. */
    public const ENTRIES_BEFORE_START = 'entries_before_start';

    /** The difference put in opening balance equity is not the one the lines now leave. */
    public const DIFFERENCE_CHANGED = 'difference_changed';

    /** No account has the opening balance equity role, so the difference has nowhere to go. */
    public const NO_OPENING_BALANCE_EQUITY = 'no_opening_balance_equity';

    // Invoicing's lists and settings (the invoicing plan's order step 6). Where the invoicing fixture names a
    // reason (tests/Support/LarkspurInvoicing/invoicing.json, conventions.refusal_reasons), the name is its own.

    /** The contact is not a customer. (The fixture's name.) */
    public const NOT_A_CUSTOMER = 'not_a_customer';

    /** The account is not an income account in the chart. (The fixture's name.) */
    public const ACCOUNT_NOT_INCOME = 'account_not_income';

    /** Payment terms that are not a whole number of days from 0 to 365. */
    public const TERMS_INVALID = 'terms_invalid';

    /** An exemption note on a customer that is not tax-exempt. */
    public const NOTE_WITHOUT_EXEMPTION = 'note_without_exemption';

    /** An item's unit price below zero or too large. */
    public const PRICE_INVALID = 'price_invalid';

    /** An item that a draft or a document names cannot be deleted. */
    public const ITEM_IN_USE = 'item_in_use';

    /** A sales tax rate that is not from 1 to 999,999 millionths. */
    public const RATE_INVALID = 'rate_invalid';

    /** Another sales tax rate starts on that date. */
    public const RATE_DATE_TAKEN = 'rate_date_taken';

    /** The change would alter the rate in force on a date an invoice was issued. */
    public const RATE_USED = 'rate_used';

    /** A sequence's next number is set forward only. */
    public const NEXT_NUMBER_NOT_FORWARD = 'next_number_not_forward';

    /** The ledger's entry sequences are never set: their numbers have no gaps. */
    public const SEQUENCE_NOT_SETTABLE = 'sequence_not_settable';

    /** The invoicing (or the payables) start date is fixed once a document is issued or recorded, or a carried-in item entered. */
    public const START_DATE_FIXED = 'start_date_fixed';

    /** The invoicing start date must be after every line already on receivables that is not the opening entry's. */
    public const START_DATE_BEFORE_RECEIVABLES = 'start_date_before_receivables';

    // Invoice drafts and issuing (the invoicing plan's order step 7). The fixture's names where it has them.

    /** The draft names no customer. */
    public const CUSTOMER_REQUIRED = 'customer_required';

    /** The customer is retired: it takes no new invoice. */
    public const CUSTOMER_RETIRED = 'customer_retired';

    /** The invoice has no line. (The fixture's name.) */
    public const NO_LINES = 'no_lines';

    /** A line's amount is $0.00, or it has no unit price. (The fixture's name.) */
    public const ZERO_LINE = 'zero_line';

    /** A line's quantity is zero or less, or missing. (The fixture's name.) */
    public const QUANTITY_NOT_ABOVE_ZERO = 'quantity_not_above_zero';

    /** A quantity that is not a number of at most 10 digits before the point and 4 after. */
    public const QUANTITY_INVALID = 'quantity_invalid';

    /** A line has no description. */
    public const DESCRIPTION_REQUIRED = 'description_required';

    /** A line names an item that does not exist. */
    public const UNKNOWN_ITEM = 'unknown_item';

    /** The invoice's total is $0.00 or less. (The fixture's name.) */
    public const TOTAL_NOT_ABOVE_ZERO = 'total_not_above_zero';

    /** The taxable lines add up to less than zero. (The fixture's name.) */
    public const TAXABLE_BELOW_ZERO = 'taxable_below_zero';

    /** A line amount or a total too large to keep. */
    public const AMOUNT_TOO_LARGE = 'amount_too_large';

    /** The due date is before the issue date. (The fixture's name.) */
    public const DUE_BEFORE_ISSUE = 'due_before_issue';

    /** A taxable line for a customer who is not exempt, and no sales tax rate in force on the issue date. (The fixture's name.) */
    public const NO_TAX_RATE = 'no_tax_rate';

    /** The invoice is dated before the invoicing start date. (The fixture's name.) */
    public const BEFORE_INVOICING_START = 'before_invoicing_start';

    /** No account holds the receivables role. */
    public const NO_RECEIVABLES_ACCOUNT = 'no_receivables_account';

    /** The invoice charges sales tax and no account holds the sales tax payable role. */
    public const NO_SALES_TAX_ACCOUNT = 'no_sales_tax_account';

    /** An issued draft cannot be changed or discarded. */
    public const DRAFT_ISSUED = 'draft_issued';

    /** The PDF could not be made, so nothing was issued. */
    public const PDF_FAILED = 'pdf_failed';

    // Voids and credit notes (the invoicing plan's order step 8). The fixture's names where it has them.

    /** The credit note's total, with the invoice's other credit notes, is more than the invoice's total, on its date or a later one. (The fixture's name.) */
    public const CREDIT_NOTE_OVER_INVOICE = 'credit_note_over_invoice';

    /** A credit note that is not void names the invoice: void the credit note first. (The fixture's name.) */
    public const CREDIT_NOTE_NAMES_INVOICE = 'credit_note_names_invoice';

    /** A write-off of the invoice stands. (The fixture's name.) */
    public const WRITE_OFF_STANDS = 'write_off_stands';

    /** The invoice is void. (The fixture's name.) */
    public const INVOICE_VOID = 'invoice_void';

    /** The document is void already, by another void. (The fixture's name.) */
    public const ALREADY_VOID = 'already_void';

    /** The void is dated before the document. (The fixture's name.) */
    public const VOID_BEFORE_DOCUMENT_DATE = 'void_before_document_date';

    /** The void would leave the customer's credit below zero on its date or a later one. (The fixture's name.) */
    public const CREDIT_BELOW_ZERO = 'credit_below_zero';

    /** The void is dated before something applied to or from the document, which it would release. */
    public const VOID_BEFORE_APPLICATION = 'void_before_application';

    /** The credit note is dated before the invoice it is on. */
    public const CREDIT_NOTE_BEFORE_INVOICE = 'credit_note_before_invoice';

    /** A carried-in invoice or credit has no lines and no entry in Anvil Books: it takes no credit note and no void. */
    public const CARRIED_IN_ITEM = 'carried_in_item';

    // Payments, credit and refunds (the invoicing plan's order step 9). The fixture's names where it has them.

    /** The amount is $0.00 or less. (The fixture's name.) */
    public const AMOUNT_NOT_ABOVE_ZERO = 'amount_not_above_zero';

    /** The money account is not of subtype bank. (The fixture's name.) */
    public const ACCOUNT_NOT_BANK = 'account_not_bank';

    /** An application names another customer's invoice, or one that does not exist. (The fixture's name.) */
    public const INVOICE_OTHER_CUSTOMER = 'invoice_other_customer';

    /** More is applied to an invoice than its open balance, on the application's date or a later one. (The fixture's name.) */
    public const APPLICATION_OVER_OPEN_BALANCE = 'application_over_open_balance';

    /** The amounts applied add up to more than the payment. (The fixture's name.) */
    public const APPLICATIONS_OVER_PAYMENT = 'applications_over_payment';

    /** The payment is more than it applies and "Keep as credit" is not ticked. (The fixture's name.) */
    public const LEFTOVER_NOT_KEPT_AS_CREDIT = 'leftover_not_kept_as_credit';

    /** An application is dated before the invoice or before the credit it comes from. (The fixture's name.) */
    public const APPLICATION_BEFORE_DOCUMENT_DATE = 'application_before_document_date';

    /** More credit is applied than the customer has, on the date or a later one. (The fixture's name.) */
    public const APPLICATION_OVER_CREDIT = 'application_over_credit';

    /** The refund is more than the customer's credit, on its date or a later one. (The fixture's name.) */
    public const REFUND_OVER_CREDIT = 'refund_over_credit';

    /** Not one of the payment methods. */
    public const METHOD_INVALID = 'method_invalid';

    /** An "Apply credit" form that applies nothing. */
    public const NOTHING_APPLIED = 'nothing_applied';

    /** Apply credit with no open invoice to apply it to (a page's reason: no service is asked). */
    public const NO_OPEN_INVOICE = 'no_open_invoice';

    /**
     * An entry an invoicing document posted (or the reversal that voided one) is corrected from the
     * document, never reversed on its own: only the document's own void reverses it.
     */
    public const ENTRY_FROM_DOCUMENT = 'entry_from_document';

    // Write-offs, carried-in items and the invoicing start date (the invoicing plan's order step 10). The fixture's
    // names where it has them.

    /** The write-off is dated before the invoice or its last application. (The fixture's name.) */
    public const WRITE_OFF_DATE_TOO_EARLY = 'write_off_date_too_early';

    /** The write-off's account is not an expense account in the chart, or is retired. (The fixture's name.) */
    public const ACCOUNT_NOT_EXPENSE = 'account_not_expense';

    /** The invoice's open balance is $0.00 on the write-off's date or a later one: there is nothing to write off. */
    public const NOTHING_TO_WRITE_OFF = 'nothing_to_write_off';

    /** From the invoicing start date a journal entry may not post to the receivables account. (The fixture's name.) */
    public const JOURNAL_TO_RECEIVABLES = 'journal_to_receivables';

    /** No invoicing start date is set, so no document can be written yet. */
    public const NO_INVOICING_START_DATE = 'no_invoicing_start_date';

    /** A carried-in item is dated on or after the invoicing start date. */
    public const CARRIED_IN_NOT_BEFORE_START = 'carried_in_not_before_start';

    /** A carried-in invoice has no number from the old books. */
    public const OLD_NUMBER_REQUIRED = 'old_number_required';

    /** Another carried-in invoice has that old number. */
    public const OLD_NUMBER_USED = 'old_number_used';

    // The screens (the invoicing plan's order step 12, section M: "Retire with a balance refused").

    /** A customer that owes something on its invoices, or holds credit, is not retired. */
    public const CUSTOMER_HAS_BALANCE = 'customer_has_balance';

    // Expenses and vendor refunds (the expenses plan's order step 7).

    /** The lines do not add up to the payment's amount. (The fixture's name.) */
    public const LINES_NOT_EQUAL_AMOUNT = 'lines_not_equal_amount';

    /** Money is paid from or into an account that is not a bank or card account, or is retired. (The fixture's name.) */
    public const ACCOUNT_NOT_MONEY = 'account_not_money';

    /** A line names an account no expense's line may name (App\Expenses\ExpenseAccounts). (The fixture's name.) */
    public const ACCOUNT_NOT_ALLOWED_ON_EXPENSE = 'account_not_allowed_on_expense';

    /** A line on payables and no vendor. (The fixture's name.) */
    public const PAYABLES_NEEDS_VENDOR = 'payables_needs_vendor';

    /** More lines than a payment may have. (The fixture's name.) */
    public const TOO_MANY_LINES = 'too_many_lines';

    /** A refund or a sales tax payment with no vendor. (The fixture's name.) */
    public const VENDOR_REQUIRED = 'vendor_required';

    /** A retired vendor takes no new expense. */
    public const VENDOR_RETIRED = 'vendor_retired';

    /** The contact is not marked a vendor. */
    public const NOT_A_VENDOR = 'not_a_vendor';

    /** A refund names something that is not one of the same vendor's expenses, or a void one. (The fixture's name.) */
    public const REFUND_LINK_NOT_ALLOWED = 'refund_link_not_allowed';

    /** A refund is more than what is left of the expense it names. (The fixture's name.) */
    public const REFUND_OVER_EXPENSE = 'refund_over_expense';

    /** A refund is dated before the expense it names. */
    public const REFUND_BEFORE_EXPENSE = 'refund_before_expense';

    // Transfers, sales tax payments and voids (the expenses plan's order step 8).

    /** A transfer's two accounts are the same one. (The fixture's name.) */
    public const TRANSFER_SAME_ACCOUNT = 'transfer_same_account';

    /** The tax paid over is more than sales tax payable holds on the payment's date. (The fixture's name.) */
    public const TAX_PAYMENT_OVER_PAYABLE = 'tax_payment_over_payable';

    /** The dates a sales tax payment covers are missing, or end before they start. (The fixture's name.) */
    public const TAX_PERIOD_INVALID = 'tax_period_invalid';

    /** A refund that is not void names the expense: void the refund first. (The fixture's name.) */
    public const REFUND_NAMES_EXPENSE = 'refund_names_expense';

    /** An expense's void is dated before the void of a refund that named it. */
    public const VOID_BEFORE_REFUND_VOID = 'void_before_refund_void';

    /** A copy names something that is not an expense, or one that is not void. */
    public const COPY_LINK_NOT_ALLOWED = 'copy_link_not_allowed';

    // Receipts (the expenses plan's order step 9).

    /** A file given as a receipt is not a PDF, JPEG, PNG or WebP, whatever its name says. (The fixture's name.) */
    public const RECEIPT_KIND = 'receipt_kind';

    /** A receipt's name says it is another kind of file than it is. */
    public const RECEIPT_NAME_DISAGREES = 'receipt_name_disagrees';

    /** A receipt is over the 10 MB a file may be. (The fixture's name.) */
    public const RECEIPT_TOO_LARGE = 'receipt_too_large';

    /** The document has as many receipts as it may (App\Expenses\Receipts::LIMIT). */
    public const RECEIPT_LIMIT = 'receipt_limit';

    /** This PHP has no gd extension, or one that can't draw this kind of picture, so no such picture is kept. */
    public const RECEIPT_PICTURES_UNAVAILABLE = 'receipt_pictures_unavailable';

    /** A picture can't be drawn again: damaged, cut short, animated, or too many pixels. */
    public const RECEIPT_PICTURE_REFUSED = 'receipt_picture_refused';

    /** The expense or transfer a receipt is for does not exist. */
    public const RECEIPT_NO_DOCUMENT = 'receipt_no_document';

    /** A receipt already taken off its document is taken off again, for another reason. */
    public const RECEIPT_ALREADY_REMOVED = 'receipt_already_removed';

    /** A copy asks to keep a receipt its voided expense no longer has, or one whose stored file is missing or changed. */
    public const RECEIPT_NOT_AVAILABLE = 'receipt_not_available';

    // Bank starts (the bank import plan's order step 6).

    /** The books' balance on the start date, less the outstanding items, is not the bank's balance. (The fixture's name.) */
    public const START_DOES_NOT_AGREE = 'start_does_not_agree';

    /** The account has a bank start that stands. */
    public const BANK_START_STANDS = 'bank_start_stands';

    /** A bank start is dated after today: the bank's balance then is not known yet. */
    public const START_DATE_IN_FUTURE = 'start_date_in_future';

    /** A line ticked as outstanding is not one of the account's own up to the start date. */
    public const NOT_A_MONEY_LINE = 'not_a_money_line';

    /** An old item has no date that can be read, or one after the books or the bank start began. */
    public const OLD_ITEM_DATE = 'old_item_date';

    /** More outstanding items than a bank start may have (App\Banking\BankStarts::ITEMS_LIMIT). */
    public const TOO_MANY_START_ITEMS = 'too_many_start_items';

    /** A bank start is taken off while a match on the account stands. */
    public const BANK_START_HAS_MATCH = 'bank_start_has_match';

    /** A bank start is taken off while a finished statement of the account stands. */
    public const BANK_START_RECONCILED = 'bank_start_reconciled';

    /** The role undeposited funds is moved, or its account made a bank or card account, while payments wait in it (R29). */
    public const PAYMENTS_WAIT_IN_ACCOUNT = 'payments_wait_in_account';

    /** An account is retired while its bank start stands. */
    public const RETIRE_BANK_START_STANDS = 'retire_bank_start_stands';

    /** An account is made something other than a bank or card account while its bank start stands. */
    public const KIND_BANK_START_STANDS = 'kind_bank_start_stands';

    // Imports of the bank's lines (the bank import plan's order step 7). The bank fixture's names where it has them.

    /** A PDF was given for a statement file. (The fixture's name.) */
    public const FILE_IS_A_PDF = 'file_is_a_pdf';

    /** A web page was given: the bank's sign-in had ended. (The fixture's name.) */
    public const FILE_IS_A_WEB_PAGE = 'file_is_a_web_page';

    /** The bank answered the download with an error. (The fixture's name.) */
    public const FILE_SIGN_ON_ERROR = 'file_sign_on_error';

    /** The file holds investment accounts only. (The fixture's name.) */
    public const FILE_INVESTMENTS_ONLY = 'file_investments_only';

    /** The file, or a line of it, is in another currency than the books. (The fixture's name.) */
    public const FILE_OTHER_CURRENCY = 'file_other_currency';

    /** A card's statement for a bank account, or a bank's for a card (R7). (The fixture's name.) */
    public const FILE_OF_ANOTHER_KIND = 'file_of_another_kind';

    /** The file's number is kept for another account in the books. (The fixture's name.) */
    public const FILE_OF_ANOTHER_ACCOUNT = 'file_of_another_account';

    /** The file is over 5 MB (App\Banking\StatementIntake::MAX_BYTES). (The fixture's name.) */
    public const FILE_TOO_LARGE = 'file_too_large';

    /** An amount in the file cannot be read; its line is named and nothing comes in. (The fixture's name.) */
    public const AMOUNT_NOT_READ = 'amount_not_read';

    /** An import is taken off while one of its lines is matched. (The fixture's name.) */
    public const IMPORT_HAS_A_MATCH = 'import_has_a_match';

    /** A line is dated inside a finished statement (R8). (The fixture's name.) */
    public const DATE_IN_RECONCILED_STATEMENT = 'date_in_reconciled_statement';

    /** The file has nothing in it. */
    public const FILE_EMPTY = 'file_empty';

    /** The file is a picture, a workbook or something else that is not text. */
    public const FILE_NOT_TEXT = 'file_not_text';

    /** The file's text is in an encoding that is not read. */
    public const FILE_ENCODING = 'file_encoding';

    /** The file is text with no dates and amounts in it. */
    public const FILE_NOT_A_STATEMENT = 'file_not_a_statement';

    /** The file has far more cells or tags than a statement has. */
    public const FILE_TOO_COMPLEX = 'file_too_complex';

    /** The file has more than 20,000 lines (App\Banking\StatementIntake::MAX_LINES). */
    public const FILE_TOO_MANY_LINES = 'file_too_many_lines';

    /** An OFX or QFX file stops before its end. */
    public const FILE_CUT_SHORT = 'file_cut_short';

    /** An OFX or QFX file is broken where a line could be lost. */
    public const FILE_DAMAGED = 'file_damaged';

    /** The bank marks the file's only statement as failed. */
    public const FILE_STATEMENT_FAILED = 'file_statement_failed';

    /** An OFX or QFX file with no bank or card statement in it. */
    public const FILE_NO_STATEMENT = 'file_no_statement';

    /** An OFX or QFX file that does not say which account it is for. */
    public const FILE_NO_ACCOUNT_NUMBER = 'file_no_account_number';

    /** A CSV file with headings and nothing below them. */
    public const FILE_NO_LINES = 'file_no_lines';

    /** A CSV file with a quotation mark that is never closed. */
    public const FILE_QUOTE_NOT_CLOSED = 'file_quote_not_closed';

    /** A CSV line with more cells than there are columns. */
    public const FILE_TOO_MANY_CELLS = 'file_too_many_cells';

    /** A date in the file cannot be read; its line is named and nothing comes in. */
    public const DATE_NOT_READ = 'date_not_read';

    /** An OFX or QFX file with a line that takes back or replaces an earlier one. */
    public const FILE_CORRECTS_LINES = 'file_corrects_lines';

    /** The account has no bank start, so nothing says which lines the books hold already. */
    public const NO_BANK_START = 'no_bank_start';

    /** A step of an import names a file that no longer waits. */
    public const FILE_NOT_WAITING = 'file_not_waiting';

    /** An import is sent before what the file needs is answered. */
    public const FILE_NEEDS_ANSWERS = 'file_needs_answers';

    /** "Import anyway" on a line whose like came in, or was taken off, since the page was shown. */
    public const IMPORT_CHANGED = 'import_changed';

    /** A line is dated on or before the bank start. */
    public const BEFORE_BANK_START = 'before_bank_start';

    /** A line is typed with a date after today. */
    public const BANK_LINE_IN_FUTURE = 'bank_line_in_future';

    /** An import is taken off while a finished statement holds some of its lines. */
    public const IMPORT_RECONCILED = 'import_reconciled';

    // Matching (the bank import plan's order step 8). The bank fixture's names where it has them.

    /** The bank lines and what is chosen in the books do not add up to the same, to the cent. (The fixture's name.) */
    public const SIDES_NOT_EQUAL = 'sides_not_equal';

    /** A match names a line of another account than its own. (The fixture's name.) */
    public const ANOTHER_ACCOUNT = 'another_account';

    /** A money line, or an item of the bank start, is in a standing match. (The fixture's name.) */
    public const MONEY_LINE_MATCHED = 'money_line_matched';

    /** A money line was settled at the bank start (R12). (The fixture's name.) */
    public const MONEY_LINE_SETTLED = 'money_line_settled';

    /** An outstanding item of the bank start is named by its ledger line (R12). (The fixture's name.) */
    public const START_ITEM_BY_ITS_LINE = 'start_item_by_its_line';

    /** A bank line is in a standing match. (The fixture's name.) */
    public const BANK_LINE_MATCHED = 'bank_line_matched';

    /** A match of the bank line was taken off since the form was opened (R11). (The fixture's name.) */
    public const LINE_CHANGED = 'line_changed';

    /** A match is taken off while a finished statement holds it. (The fixture's name.) */
    public const MATCH_RECONCILED = 'match_reconciled';

    /** A bank line's import was taken off, or it is dated on or before the bank start (R27). */
    public const BANK_LINE_NOT_COUNTED = 'bank_line_not_counted';

    /** Lines in the books alone are matched to each other with no reason (R13a). (The fixture's name.) */
    public const GROUP_WITHOUT_A_REASON = 'group_without_a_reason';

    /** A match with no bank line, and fewer than two lines in the books. */
    public const MATCH_NEEDS_LINES = 'match_needs_lines';

    /** More lines than a match may have (App\Banking\BankMatches::LINES_LIMIT). */
    public const TOO_MANY_MATCH_LINES = 'too_many_match_lines';

    // Deposits (the bank import plan's order step 9). The bank fixture's names where it has them.

    /** A payment is in a deposit that stands, so it is not voided, nor put in another. (The fixture's name.) */
    public const PAYMENT_IN_DEPOSIT = 'payment_in_deposit';

    /** A deposit is voided while a return stands for one of its payments (R15). (The fixture's name.) */
    public const DEPOSIT_HAS_RETURN = 'deposit_has_return';

    /** A return is voided (R15). (The fixture's name.) */
    public const RETURN_NOT_VOIDED = 'return_not_voided';

    /** A deposit with no payment and no other line. */
    public const DEPOSIT_EMPTY = 'deposit_empty';

    /** A deposit names a payment that does not exist. */
    public const DEPOSIT_PAYMENT_UNKNOWN = 'deposit_payment_unknown';

    /** A deposit names a payment twice. */
    public const DEPOSIT_PAYMENT_TWICE = 'deposit_payment_twice';

    /** A deposit names a void payment. */
    public const DEPOSIT_PAYMENT_VOID = 'deposit_payment_void';

    /** A deposit names a payment that went straight into a bank account. */
    public const DEPOSIT_PAYMENT_NOT_UNDEPOSITED = 'deposit_payment_not_undeposited';

    /** A deposit is dated before a payment it holds was received. */
    public const DEPOSIT_BEFORE_PAYMENT = 'deposit_before_payment';

    /** A deposit is dated before the void of an earlier deposit that held one of its payments. */
    public const DEPOSIT_BEFORE_DEPOSIT_VOID = 'deposit_before_deposit_void';

    /** A payment's void is dated before the void of a deposit that held it. */
    public const VOID_BEFORE_DEPOSIT_VOID = 'void_before_deposit_void';

    /** More payments than a deposit may hold (App\Banking\Deposits::PAYMENTS_LIMIT). */
    public const TOO_MANY_DEPOSIT_PAYMENTS = 'too_many_deposit_payments';

    // Recording from a bank line, a void after matching, and a returned payment (the bank import plan's order step 10).
    // The bank fixture's names where it has them.

    /** An entry is reversed while a line of it is matched to the bank's. (The fixture's name.) */
    public const ENTRY_MATCHED = 'entry_matched';

    /** An entry is reversed while a line of it is on a finished statement. (The fixture's name.) */
    public const ENTRY_RECONCILED = 'entry_reconciled';

    /** An entry is reversed while a bank start that settled a line of it stands (R19). (The fixture's name.) */
    public const ENTRY_SETTLED = 'entry_settled';

    /** What is recorded from a bank line is of another amount than the line. */
    public const RECORDED_AMOUNT_DIFFERS = 'recorded_amount_differs';

    /** What is recorded from a bank line is on another account than the line. */
    public const RECORDED_ACCOUNT_DIFFERS = 'recorded_account_differs';

    /** What is recorded from a bank line is dated after the line. */
    public const RECORDED_AFTER_THE_BANK = 'recorded_after_the_bank';

    /** Money in is recorded from a line of money out, or the other way round. */
    public const RECORDED_WRONG_WAY = 'recorded_wrong_way';

    /** The payment picked as returned is of another amount than the bank's line. */
    public const RETURN_AMOUNT_DIFFERS = 'return_amount_differs';

    /** The payment picked as returned went into another account than the bank's line is on. */
    public const RETURN_OF_ANOTHER_ACCOUNT = 'return_of_another_account';

    /** The payment picked as returned is in undeposited funds, in no deposit that stands. */
    public const RETURN_NOT_DEPOSITED = 'return_not_deposited';

    /** The bank's line is dated before the deposit that took the payment to the bank. */
    public const RETURN_BEFORE_DEPOSIT = 'return_before_deposit';

    /** A bank rule says no words to look for. */
    public const BANK_RULE_NEEDS_WORDS = 'bank_rule_needs_words';

    /** One of a bank rule's choices (how the words fit, which way the money goes, what it suggests) is none of those there are. */
    public const BANK_RULE_CHOICE = 'bank_rule_choice';

    /** A bank rule suggests an expense for money in, or a vendor's refund for money out. */
    public const BANK_RULE_WRONG_WAY = 'bank_rule_wrong_way';

    /** A bank rule suggests a transfer and names a vendor. */
    public const BANK_RULE_TRANSFER_VENDOR = 'bank_rule_transfer_vendor';

    /** A bank rule is changed to say what another in use says. */
    public const BANK_RULE_TWICE = 'bank_rule_twice';

    /** A bank rule that was removed is changed. */
    public const BANK_RULE_REMOVED = 'bank_rule_removed';

    /** The bank rules are not the ones, or not in the order, the form was made from. */
    public const BANK_RULES_CHANGED = 'bank_rules_changed';

    /** What is recorded from a bank line names a bank rule that is not there. */
    public const UNKNOWN_BANK_RULE = 'unknown_bank_rule';

    /** What a bank rule suggested for this line was recorded and undone before. */
    public const BANK_RULE_UNDONE = 'bank_rule_undone';

    // Finishing a statement (the bank import plan's order step 12). The bank fixture's names where it has them.

    /** A statement is finished while a bank line up to its end date is not matched. (The fixture's name.) */
    public const BANK_LINE_UNMATCHED = 'bank_line_unmatched';

    /** The bank start's balance and the bank's lines do not come to the closing balance. (The fixture's name.) */
    public const CLOSING_BALANCE_DIFFERS = 'closing_balance_differs';

    /** A statement ends on or before the account's last finished one, or its bank start (R2). (The fixture's name.) */
    public const END_DATE_NOT_LATER = 'end_date_not_later';

    /** A statement ends after today: the bank has not closed it. */
    public const STATEMENT_NOT_ENDED = 'statement_not_ended';

    /** A statement is undone while a later one of the account is finished. (The fixture's name.) */
    public const NOT_THE_LATEST_STATEMENT = 'not_the_latest_statement';

    // Bills (the bills plan's order step 3).

    /** From the payables start date an entry that is not a bill's, a bill payment's, a vendor credit's or its refund's may not post to the payables account. (The fixture's name.) */
    public const PAYABLES_ONLY_THROUGH_BILLS = 'payables_only_through_bills';

    /** The payables start date must be after every line already on payables that is not the opening entry's. */
    public const START_DATE_BEFORE_PAYABLES = 'start_date_before_payables';

    // Bills themselves (the bills plan's order step 4).

    /** A bill, or a carried-in item, while no payables start date is set. */
    public const NO_PAYABLES_START_DATE = 'no_payables_start_date';

    /** A bill is dated before the payables start date: what was owed then is carried in. */
    public const BEFORE_PAYABLES_START = 'before_payables_start';

    /** No account has the payables role. */
    public const NO_PAYABLES_ACCOUNT = 'no_payables_account';

    /** A bill's line names an account it may not: payables, or one an expense's line may not name either. (The fixture's name.) */
    public const ACCOUNT_NOT_ALLOWED_ON_BILL = 'account_not_allowed_on_bill';

    /** Another bill of the vendor that is not void has the number, and "This is another bill" is not ticked (G12). (The fixture's name.) */
    public const DUPLICATE_BILL_NUMBER = 'duplicate_bill_number';

    /** A bill is voided while a payment or a credit is applied to it. The sentence names each. (The fixture's name.) */
    public const BILL_HAS_APPLICATIONS = 'bill_has_applications';

    // What settles bills (the bills plan's order step 5). The rest of its refusals are invoicing's own names, with sentences of their own.

    /** A payment, a credit or a use of one names a bill that is not the vendor's. (The fixture's name.) */
    public const BILL_OTHER_VENDOR = 'bill_other_vendor';

    /** A void bill takes no payment and no credit. */
    public const BILL_VOID = 'bill_void';

    /** The credits for one bill, void ones left out, would come to more than the bill. (The fixture's name.) */
    public const CREDIT_OVER_BILL = 'credit_over_bill';

    /** What is used, or paid back, is not a credit or a payment of this vendor's. */
    public const CREDIT_OTHER_VENDOR = 'credit_other_vendor';

    /** A payment or a credit is voided while the vendor has paid some of it back. The sentence names each refund. */
    public const CREDIT_WAS_REFUNDED = 'credit_was_refunded';

    /** What a refund of credits is said to be drawn from does not add up to it. */
    public const DRAWS_NOT_EQUAL_REFUND = 'draws_not_equal_refund';

    /** What was applied to a bill was taken off already, with another date or reason. */
    public const APPLICATION_ALREADY_RELEASED = 'application_already_released';

    /** Something is taken off a bill on a day before it was put on. */
    public const RELEASE_BEFORE_APPLICATION = 'release_before_application';

    /** A vendor that is owed something, or holds a credit, is not retired. (The fixture's name.) */
    public const VENDOR_HAS_BALANCE = 'vendor_has_balance';

    // The payment run (the bills plan's order step 6).

    /** A payment run with no bill ticked. */
    public const RUN_NEEDS_A_BILL = 'run_needs_a_bill';

    /** A bill of a payment run is owed more than the run would pay: more than its question page showed. */
    public const RUN_PAYS_IN_FULL = 'run_pays_in_full';

    // Schedules (the recurring documents plan's order step 3).

    /** The schedule was changed, or retired, since the page was opened: its version is not the page's. (The fixture's name.) */
    public const SCHEDULE_CHANGED_ELSEWHERE = 'schedule_changed_elsewhere';

    /** A retired schedule does not change. */
    public const SCHEDULE_RETIRED = 'schedule_retired';

    /** How often is a whole number of weeks or months, from 1 to 99. */
    public const HOW_OFTEN_INVALID = 'how_often_invalid';

    /** A schedule's last date is before its first. */
    public const LAST_DATE_BEFORE_FIRST = 'last_date_before_first';

    /** A schedule's number of times is a whole number from 1 to 999. */
    public const TIMES_INVALID = 'times_invalid';

    /** A schedule ends on a last date or after a number of times, not both. */
    public const LAST_DATE_AND_TIMES = 'last_date_and_times';

    /** A change of a schedule's first date, or of how often, would leave out a date that is answered. */
    public const ANSWERED_DATE_LEFT_OUT = 'answered_date_left_out';

    // Answering a schedule's date (the recurring documents plan's order step 4).

    /** The date is not one of the schedule's. (The fixture's name.) */
    public const NOT_A_SCHEDULE_DATE = 'not_a_schedule_date';

    /** The date is one of the schedule's and has not come yet. (The fixture's name.) */
    public const DATE_NOT_DUE_YET = 'date_not_due_yet';

    /** The date has an answer that stands. (The fixture's name.) */
    public const DATE_ANSWERED = 'date_answered';

    /** The page was opened for another attempt than the one now open. (The fixture's name.) */
    public const ATTEMPT_IS_OVER = 'attempt_is_over';

    /** The schedule can't be answered with an expense recorded already: its kind, or no contact or no amount. */
    public const LINK_NOT_OFFERED = 'link_not_offered';

    /** The expense is not one the date could be: another kind, contact or amount, too far from the date, or void. */
    public const LINK_DOES_NOT_FIT = 'link_does_not_fit';

    /** The expense is the answer to a schedule's date already. */
    public const LINK_EXPENSE_NAMED = 'link_expense_named';

    // Estimates (the plan for 0.13, order steps 3 to 5).

    /** The good-until date is before the estimate's date. (The fixture's name.) */
    public const GOOD_UNTIL_BEFORE_DATE = 'good_until_before_date';

    /** The answer is not accepted, declined or withdrawn. */
    public const ANSWER_UNKNOWN = 'answer_unknown';

    /** The answer's date is before the estimate's. (The fixture's name.) */
    public const ANSWER_BEFORE_ESTIMATE = 'answer_before_estimate';

    /** The estimate was replaced: it takes no answer, is not copied to an invoice and is not replaced again. (The fixture's name.) */
    public const ESTIMATE_REPLACED = 'estimate_replaced';

    /** An estimate that replaces another is for another contact than that one. */
    public const REPLACES_ANOTHER_CONTACTS = 'replaces_another_contacts';

    /** A line of the estimate is on an invoice or an invoice draft, so it is not replaced. (The fixture's name.) */
    public const ESTIMATE_HAS_INVOICED_LINES = 'estimate_has_invoiced_lines';

    /** The estimate's last answer is declined or withdrawn, so it is not copied to an invoice. (The fixture's name.) */
    public const ESTIMATE_DECLINED_OR_WITHDRAWN = 'estimate_declined_or_withdrawn';

    /** No line of the estimate was chosen to copy. (The fixture's name.) */
    public const NO_LINES_CHOSEN = 'no_lines_chosen';

    /** A line chosen is on an invoice or an invoice draft already, and the tick to take it again was not given. (The fixture's name.) */
    public const LINE_TAKEN = 'line_taken';

    /** A line chosen is not one of the estimate's. */
    public const UNKNOWN_ESTIMATE_LINE = 'unknown_estimate_line';

    /** The copy form was sent again after the invoice draft it made was discarded. */
    public const COPIED_DRAFT_DISCARDED = 'copied_draft_discarded';

    // An entry with a date to reverse on (the recurring documents plan's section M).

    /** A draft's date to reverse on is not after its entry's date. (The fixture's name.) */
    public const REVERSE_ON_NOT_AFTER_ENTRY = 'reverse_on_not_after_entry';

    private const SENTENCES = [
        self::FEWER_THAN_TWO_LINES => 'The entry has fewer than two lines.',
        self::ZERO_AMOUNT => 'A line is $0.00.',
        self::UNBALANCED => 'The lines do not add up to zero: debits and credits differ.',
        self::UNKNOWN_ACCOUNT => 'A line names an account that is not in the chart.',
        self::RETIRED_ACCOUNT => 'A line names an account retired on or before today.',
        self::BEFORE_BOOKS_START => 'The entry is dated before the books\' start date, the date of the opening entry.',
        self::DATE_IN_CLOSED_BOOKS => 'The entry is dated on or before the date the books are closed through.',
        self::REVERSAL_BEFORE_ORIGINAL => 'A reversal is dated before the entry it reverses.',
        self::ALREADY_REVERSED => 'The entry has been reversed already; an entry is reversed once.',
        self::OPENING_ENTRY_LOCKED => 'The opening entry cannot be reversed once its date is in closed books; correct it with ordinary entries.',
        self::NOT_A_MONTH_END => 'The books close through the last day of a month only.',
        self::REASON_REQUIRED => 'Reopening the books needs a reason.',
        self::CONTACT_REQUIRED => 'A line on receivables or payables must name a customer or vendor.',
        self::UNKNOWN_CONTACT => 'A line names a contact that does not exist.',
        self::NOT_LATER_THAN_LOCK => 'The books are already closed through that date or later.',
        self::NOT_EARLIER_THAN_LOCK => 'Reopening moves the closed-through date earlier; the books are not closed through a later date.',
        self::PERIOD_NOT_ENDED => 'The books can be closed only through a date that has passed.',
        self::YEAR_END_NEEDS_YEAR_CLOSE => 'That is the last day of a fiscal year: close the year, which runs its checklist first.',
        self::CHECKLIST_FAILED => 'The year close checklist does not pass.',
        self::DRAFT_POSTED => 'The draft is posted: it is the source of its entry and does not change.',
        self::DRAFT_CHANGED_ELSEWHERE => 'The draft was changed somewhere else since it was opened.',
        self::DATE_REQUIRED => 'The entry needs a date.',
        self::CODE_INVALID => 'A code is 3 to 6 digits.',
        self::CODE_USED => 'That code is already used. Each code is used once.',
        self::CODE_REPEATED => 'The file gives the same code on two rows. Each code is used once.',
        self::NAME_REQUIRED => 'Give it a name.',
        self::TOO_LONG => 'A field is longer than it can be.',
        self::UNKNOWN_TYPE => 'The type must be asset, liability, equity, income or expense.',
        self::UNKNOWN_SUBTYPE => 'That is not one of the subtypes.',
        self::SUBTYPE_MISMATCH => 'The subtype belongs to another type.',
        self::TYPE_FIXED => 'The type can\'t change: entries are posted to this account.',
        self::UNKNOWN_ROLE => 'That is not one of the roles.',
        self::ROLE_TYPE_MISMATCH => 'The role needs an account of another type.',
        self::ROLE_TAKEN => 'Another account holds that role. One account holds each role.',
        self::ROLE_CANNOT_BE_DROPPED => 'A role moves to another account; it can\'t be taken away.',
        self::ROLE_NEEDS_UNUSED_ACCOUNT => 'Receivables and payables move only to an account with no lines yet: every line on them names a contact.',
        self::RETIRE_WITH_BALANCE => 'The account wasn\'t retired: it has a balance. Move the balance to another account with a journal entry, then retire it.',
        self::RETIRE_ROLE_HELD => 'The account holds a role. Move the role to another account first, then retire it.',
        self::CHART_NOT_EMPTY => 'The chart already has accounts; a starting chart is added only to an empty one.',
        self::CUSTOMER_OR_VENDOR => 'Mark the contact a customer, a vendor or both.',
        self::FILE_UNREADABLE => 'The file can\'t be read as a CSV file.',
        self::DATE_INVALID => 'Give a date as YYYY-MM-DD.',
        self::NOT_YES_OR_NO => 'The cell must be yes or no.',
        self::AMOUNT_INVALID => 'An amount can\'t be read.',
        self::DEBIT_AND_CREDIT => 'A row gives both a debit and a credit. Give one of them.',
        self::ACCOUNT_AMBIGUOUS => 'The name matches more than one account. Give the code instead.',
        self::CONTACT_AMBIGUOUS => 'The name matches more than one contact.',
        self::OPENING_ENTRY_EXISTS => 'The books already have an opening entry. Correct it instead of entering another.',
        self::NO_OPENING_ENTRY => 'There is no opening entry to correct.',
        self::ENTRIES_BEFORE_START => 'An entry is dated before that start date. The start date must be on or before the first entry.',
        self::DIFFERENCE_CHANGED => 'The difference has changed since it was put in opening balance equity. Check the lines and choose again.',
        self::NO_OPENING_BALANCE_EQUITY => 'No account holds the opening balance equity role, so the difference can\'t go there. Correct the lines.',
        self::NOT_A_CUSTOMER => 'The contact is not a customer.',
        self::ACCOUNT_NOT_INCOME => 'Choose an income account that is in the chart and not retired.',
        self::TERMS_INVALID => 'Payment terms are a whole number of days from 0 (due on receipt) to 365.',
        self::NOTE_WITHOUT_EXEMPTION => 'An exemption note is kept only for a customer marked tax-exempt.',
        self::PRICE_INVALID => 'A unit price is $0.00 or more, and less than $1,000,000,000.00.',
        self::ITEM_IN_USE => 'The item is on a draft or an invoice, so it can\'t be deleted. Retire it instead.',
        self::RATE_INVALID => 'A sales tax rate is above 0% and below 100%, to four places (8.875% is 8.875).',
        self::RATE_DATE_TAKEN => 'Another sales tax rate starts on that date. One rate is in force at a time.',
        self::RATE_USED => 'An invoice was issued at the rate in force on that date, so it can\'t change. Add a new rate from a later date instead.',
        self::NEXT_NUMBER_NOT_FORWARD => 'The next number can only move forward, past every number already given.',
        self::SEQUENCE_NOT_SETTABLE => 'The ledger\'s entry numbers have no gaps, so their next number is never set.',
        self::START_DATE_FIXED => 'The invoicing start date is fixed once an invoice, credit note, payment, refund, write-off or carried-in item exists.',
        self::START_DATE_BEFORE_RECEIVABLES => 'A journal entry on receivables is dated on or after that date. From the invoicing start date receivables move only through invoices, credit notes, payments, refunds and write-offs, so start invoicing after it.',
        self::CUSTOMER_REQUIRED => 'Choose the customer.',
        self::CUSTOMER_RETIRED => 'The customer is retired, so it takes no new invoice. Restore the customer first.',
        self::NO_LINES => 'The invoice has no lines. Add at least one.',
        self::ZERO_LINE => 'A line is $0.00. Give it a quantity and a price, or remove it.',
        self::QUANTITY_NOT_ABOVE_ZERO => 'A line\'s quantity must be above zero.',
        self::QUANTITY_INVALID => 'A quantity is a number with at most 10 digits before the point and 4 after.',
        self::DESCRIPTION_REQUIRED => 'Every line needs a description.',
        self::UNKNOWN_ITEM => 'A line names an item that is not in the items list.',
        self::TOTAL_NOT_ABOVE_ZERO => 'The invoice\'s total is $0.00 or less. An invoice asks for more than nothing.',
        self::TAXABLE_BELOW_ZERO => 'The taxable lines add up to less than zero.',
        self::AMOUNT_TOO_LARGE => 'An amount is too large: a line or a total is at most $999,999,999,999.99.',
        self::DUE_BEFORE_ISSUE => 'The due date is before the issue date.',
        self::NO_TAX_RATE => 'A line is taxable and no sales tax rate is in force on the issue date. Add the rate under Sales › Sales tax, or mark the line not taxable.',
        self::BEFORE_INVOICING_START => 'The invoice is dated before the invoicing start date.',
        self::NO_RECEIVABLES_ACCOUNT => 'No account holds the receivables role, so the invoice has nowhere to post what is owed.',
        self::NO_SALES_TAX_ACCOUNT => 'No account holds the sales tax payable role, so the invoice has nowhere to post its sales tax.',
        self::DRAFT_ISSUED => 'The draft is issued: it is the source of its invoice and does not change.',
        self::PDF_FAILED => 'The invoice\'s PDF could not be made, so the invoice was not issued and no number was used.',
        self::CREDIT_NOTE_OVER_INVOICE => 'A credit note, with any earlier ones on the invoice, can be at most the invoice\'s total.',
        self::CREDIT_NOTE_NAMES_INVOICE => 'A credit note names the invoice. Void the credit note first, then void the invoice.',
        self::WRITE_OFF_STANDS => 'A write-off of the invoice stands. Undo the write-off first.',
        self::INVOICE_VOID => 'The invoice is void.',
        self::ALREADY_VOID => 'It is void already; a document is voided once.',
        self::VOID_BEFORE_DOCUMENT_DATE => 'A void is dated on or after the document it voids.',
        self::CREDIT_BELOW_ZERO => 'The void would leave the customer\'s credit below zero.',
        self::VOID_BEFORE_APPLICATION => 'Something applied is dated after the void. Date the void on or after it.',
        self::CREDIT_NOTE_BEFORE_INVOICE => 'A credit note is dated on or after the invoice it is on.',
        self::CARRIED_IN_ITEM => 'A carried-in item has no lines and no entry in Anvil Books: it takes payments, credit and a write-off, not a credit note or a void.',
        self::AMOUNT_NOT_ABOVE_ZERO => 'The amount must be above $0.00.',
        self::ACCOUNT_NOT_BANK => 'Choose a bank-type account: the money goes into or comes out of a bank account or a cash box kept as one.',
        self::INVOICE_OTHER_CUSTOMER => 'An invoice chosen is not one of this customer\'s.',
        self::APPLICATION_OVER_OPEN_BALANCE => 'More is applied to an invoice than its open balance.',
        self::APPLICATIONS_OVER_PAYMENT => 'The amounts applied add up to more than the payment.',
        self::LEFTOVER_NOT_KEPT_AS_CREDIT => 'The payment is more than the invoices it applies to. Tick "Keep as credit", or change the amounts.',
        self::APPLICATION_BEFORE_DOCUMENT_DATE => 'Credit is applied on or after the invoice\'s date and the date of the payment or credit it comes from.',
        self::APPLICATION_OVER_CREDIT => 'More credit is applied than the customer has.',
        self::REFUND_OVER_CREDIT => 'A refund can be at most the customer\'s credit.',
        self::METHOD_INVALID => 'The method is check, cash, card, bank transfer or other.',
        self::NOTHING_APPLIED => 'Give an amount to apply to at least one invoice.',
        self::NO_OPEN_INVOICE => 'Apply credit needs an open invoice, and the customer has none.',
        self::ENTRY_FROM_DOCUMENT => 'The entry was posted by a document, so it is corrected from the document: void it there.',
        self::WRITE_OFF_DATE_TOO_EARLY => 'A write-off is dated on or after the invoice and its last payment or credit.',
        self::ACCOUNT_NOT_EXPENSE => 'Choose an expense account that is in the chart and not retired.',
        self::NOTHING_TO_WRITE_OFF => 'Nothing is owed on the invoice, so there is nothing to write off.',
        self::JOURNAL_TO_RECEIVABLES => 'Receivables move only through invoices, credit notes, payments, refunds and write-offs.',
        self::NO_INVOICING_START_DATE => 'Set the invoicing start date in Settings › Invoicing first.',
        self::CARRIED_IN_NOT_BEFORE_START => 'A carried-in item is dated before the invoicing start date.',
        self::OLD_NUMBER_REQUIRED => 'Give the invoice\'s number in the old books.',
        self::OLD_NUMBER_USED => 'Another carried-in invoice has that number.',
        self::CUSTOMER_HAS_BALANCE => 'The customer wasn\'t retired: it owes something or holds credit. Settle its invoices and its credit, then retire it.',
        self::LINES_NOT_EQUAL_AMOUNT => 'The lines do not add up to the payment\'s amount.',
        self::ACCOUNT_NOT_MONEY => 'Choose a bank or card account that is in the chart and not retired: money is paid from and into those only.',
        self::ACCOUNT_NOT_ALLOWED_ON_EXPENSE => 'A line names an account an expense can\'t go to.',
        self::PAYABLES_NEEDS_VENDOR => 'A line on payables needs a vendor: payables are kept by vendor.',
        self::TOO_MANY_LINES => 'A payment has at most 100 lines.',
        self::VENDOR_REQUIRED => 'Choose the vendor.',
        self::VENDOR_RETIRED => 'The vendor is retired, so it takes no new expense.',
        self::NOT_A_VENDOR => 'The contact is not marked a vendor.',
        self::REFUND_LINK_NOT_ALLOWED => 'A refund can name only an expense of the same vendor that is not void.',
        self::REFUND_OVER_EXPENSE => 'A refund can be at most what is left of the expense it names.',
        self::REFUND_BEFORE_EXPENSE => 'A refund is dated on or after the expense it names.',
        self::TRANSFER_SAME_ACCOUNT => 'A transfer moves money between two different accounts.',
        self::TAX_PAYMENT_OVER_PAYABLE => 'The tax paid over is more than sales tax payable holds on that date.',
        self::TAX_PERIOD_INVALID => 'Give the first and the last day the payment covers.',
        self::REFUND_NAMES_EXPENSE => 'A refund names the expense. Void the refund first, then void the expense.',
        self::VOID_BEFORE_REFUND_VOID => 'A refund of the expense was voided later. Date the void on or after that.',
        self::COPY_LINK_NOT_ALLOWED => 'A copy can name only an expense that is void.',
        self::RECEIPT_KIND => 'A receipt is a PDF, JPEG, PNG or WebP file.',
        self::RECEIPT_NAME_DISAGREES => 'The file\'s name says it is another kind of file than it is.',
        self::RECEIPT_TOO_LARGE => 'A receipt is at most 10 MB.',
        self::RECEIPT_LIMIT => 'A document keeps at most 10 receipts.',
        self::RECEIPT_PICTURES_UNAVAILABLE => 'This server can\'t keep pictures as receipts: its PHP needs the gd extension. A PDF can still be added.',
        self::RECEIPT_PICTURE_REFUSED => 'The picture can\'t be read. Save it again, or add it as a PDF.',
        self::RECEIPT_NO_DOCUMENT => 'The expense or transfer the receipt is for does not exist.',
        self::RECEIPT_ALREADY_REMOVED => 'The receipt was removed already.',
        self::RECEIPT_NOT_AVAILABLE => 'A receipt chosen for the copy can\'t be kept with it.',
        self::START_DOES_NOT_AGREE => 'The books\' balance on the start date, less what was outstanding, is not the bank\'s balance.',
        self::BANK_START_STANDS => 'The account has a bank start already. Take it off first, then give another.',
        self::START_DATE_IN_FUTURE => 'The start date is after today. Give a day whose balance the bank has already stated.',
        self::NOT_A_MONEY_LINE => 'Something ticked as outstanding is not on this account up to the start date.',
        self::OLD_ITEM_DATE => 'An old item needs the date it was written, on or before the day the books start.',
        self::TOO_MANY_START_ITEMS => 'A bank start has at most 1,000 outstanding items.',
        self::BANK_START_HAS_MATCH => 'A bank line of the account is matched. Take its matches off first, then the start.',
        self::BANK_START_RECONCILED => 'A statement of the account is reconciled. Undo its statements first, then take off the start.',
        self::PAYMENTS_WAIT_IN_ACCOUNT => 'Customers\' payments are waiting in undeposited funds. Deposit them, or void them, first.',
        self::RETIRE_BANK_START_STANDS => 'The account has a bank start. Take the bank start off first, then retire it.',
        self::KIND_BANK_START_STANDS => 'The account has a bank start, so it stays a bank or card account. Take the bank start off first.',
        self::FILE_IS_A_PDF => 'The file is a PDF. Download the statement as CSV, OFX or QFX instead.',
        self::FILE_IS_A_WEB_PAGE => 'The file is a web page, not a statement. Sign in at the bank and download it again.',
        self::FILE_SIGN_ON_ERROR => 'The bank answered this download with an error, so the file holds no statement.',
        self::FILE_INVESTMENTS_ONLY => 'The file holds an investment account only. Bank and credit card statements are read.',
        self::FILE_OTHER_CURRENCY => 'The file is in another currency than your books.',
        self::FILE_OF_ANOTHER_KIND => 'The file is a statement of another kind of account than the one chosen.',
        self::FILE_OF_ANOTHER_ACCOUNT => 'The file is for another account in your books.',
        self::FILE_TOO_LARGE => 'The file is over 5 MB, the most that is read. Download a shorter period.',
        self::AMOUNT_NOT_READ => 'An amount in the file can\'t be read. Nothing was brought in.',
        self::IMPORT_HAS_A_MATCH => 'A line of the import is matched. Take its match off first, then the import.',
        self::DATE_IN_RECONCILED_STATEMENT => 'The line is dated inside a reconciled statement. Undo that statement first.',
        self::FILE_EMPTY => 'The file is empty.',
        self::FILE_NOT_TEXT => 'The file is not text, so it is not a CSV, OFX or QFX statement.',
        self::FILE_ENCODING => 'The file\'s text is in an encoding that is not read.',
        self::FILE_NOT_A_STATEMENT => 'The file holds no lines with a date and an amount, so it is not a statement.',
        self::FILE_TOO_COMPLEX => 'The file has far more cells or tags than a statement has, so it was not read.',
        self::FILE_TOO_MANY_LINES => 'The file has more than 20,000 lines, the most that is read. Download a shorter period.',
        self::FILE_CUT_SHORT => 'The file stops before its end, so lines may be missing. Download it again.',
        self::FILE_DAMAGED => 'The file is damaged, so a line could be missed or read wrongly. Download it again.',
        self::FILE_STATEMENT_FAILED => 'The bank marks the statement in this file as failed. Download it again.',
        self::FILE_NO_STATEMENT => 'The file holds no bank or credit card statement.',
        self::FILE_NO_ACCOUNT_NUMBER => 'The file does not say which account it is for.',
        self::FILE_NO_LINES => 'The file has column names and no lines below them.',
        self::FILE_QUOTE_NOT_CLOSED => 'A quotation mark in the file is never closed, so its lines can\'t be told apart.',
        self::FILE_TOO_MANY_CELLS => 'A line of the file has more cells than there are columns.',
        self::DATE_NOT_READ => 'A date in the file can\'t be read. Nothing was brought in.',
        self::FILE_CORRECTS_LINES => 'A line of the file changes or takes back an earlier one, which is not read.',
        self::NO_BANK_START => 'The account has no bank start yet. Give one first.',
        self::FILE_NOT_WAITING => 'The file is no longer waiting: it was imported, cancelled, refused, or left for more than a day. Choose it again.',
        self::FILE_NEEDS_ANSWERS => 'Something about the file is still to be answered, so nothing was brought in.',
        self::IMPORT_CHANGED => 'The account\'s lines like this one have changed since the page was shown. Look at the list again.',
        self::BEFORE_BANK_START => 'The line is dated on or before the bank start, whose balance already holds it.',
        self::BANK_LINE_IN_FUTURE => 'The line is dated after today. Type what the bank has already shown.',
        self::IMPORT_RECONCILED => 'Lines of the import are on a reconciled statement. Undo that statement first.',
        self::SIDES_NOT_EQUAL => 'The bank\'s side and the books\' side do not add up to the same amount. Choose other lines, or record what the difference is.',
        self::ANOTHER_ACCOUNT => 'A line is on another account. Both sides of a match are on one account.',
        self::MONEY_LINE_MATCHED => 'A line in the books is matched already. Take that match off first, or choose another line.',
        self::MONEY_LINE_SETTLED => 'A line in the books was already at the bank when the bank start was given, so it is not matched.',
        self::START_ITEM_BY_ITS_LINE => 'A line in the books was outstanding at the bank start. Choose it from the start\'s outstanding items.',
        self::BANK_LINE_MATCHED => 'A bank line is matched already. Take that match off first, or choose another line.',
        self::LINE_CHANGED => 'A bank line has changed since you opened the form. Look at it again.',
        self::MATCH_RECONCILED => 'The match is on a reconciled statement. Undo that statement first.',
        self::BANK_LINE_NOT_COUNTED => 'A bank line no longer counts: its import was taken off, or it is dated on or before the bank start.',
        self::GROUP_WITHOUT_A_REASON => 'Say why these lines in the books are matched to each other: none of the bank\'s lines is chosen.',
        self::MATCH_NEEDS_LINES => 'Choose at least one of the bank\'s lines, or two or more lines in the books that add up to $0.00.',
        self::TOO_MANY_MATCH_LINES => 'A match has at most 500 lines. Match them in smaller groups.',
        self::PAYMENT_IN_DEPOSIT => 'The payment is in a deposit that stands. Void the deposit first.',
        self::DEPOSIT_HAS_RETURN => 'The bank returned a payment of the deposit, so the deposit stays as it is.',
        self::RETURN_NOT_VOIDED => 'A returned payment is not voided: it records what the bank did.',
        self::DEPOSIT_EMPTY => 'Choose at least one payment, or add a line for what the deposit is.',
        self::DEPOSIT_PAYMENT_UNKNOWN => 'A payment in the deposit does not exist. Choose from the payments waiting in undeposited funds.',
        self::DEPOSIT_PAYMENT_TWICE => 'A payment is given twice. A payment is in a deposit once.',
        self::DEPOSIT_PAYMENT_VOID => 'A payment in the deposit is void, so there is nothing to deposit.',
        self::DEPOSIT_PAYMENT_NOT_UNDEPOSITED => 'A payment in the deposit was not received into undeposited funds, so it is not waiting for a deposit.',
        self::DEPOSIT_BEFORE_PAYMENT => 'A deposit is dated on or after every payment in it.',
        self::DEPOSIT_BEFORE_DEPOSIT_VOID => 'A payment in the deposit was in another, voided later. Date this one on or after that void.',
        self::VOID_BEFORE_DEPOSIT_VOID => 'A deposit that held the payment was voided later. Date the void on or after that.',
        self::TOO_MANY_DEPOSIT_PAYMENTS => 'A deposit holds at most 500 payments. Record it as two.',
        self::ENTRY_MATCHED => 'This is matched to the bank\'s line. Take the match off first.',
        self::ENTRY_RECONCILED => 'This is on a reconciled statement. It cannot be voided.',
        self::ENTRY_SETTLED => 'This was already at the bank when the bank start was given. It cannot be voided while that start stands.',
        self::RECORDED_AMOUNT_DIFFERS => 'The amount is not the bank\'s. What is recorded from a line of the bank\'s is of the line\'s own amount.',
        self::RECORDED_ACCOUNT_DIFFERS => 'The account is not the bank line\'s. What is recorded from a line of the bank\'s is on the line\'s own account.',
        self::RECORDED_AFTER_THE_BANK => 'The date is after the bank\'s. Give the bank\'s date or an earlier one.',
        self::RECORDED_WRONG_WAY => 'The bank\'s line goes the other way: this kind can\'t be recorded from it.',
        self::RETURN_AMOUNT_DIFFERS => 'The payment is not of the amount the bank took back. Choose the payment of that amount.',
        self::RETURN_OF_ANOTHER_ACCOUNT => 'The payment did not go into the account the bank\'s line is on.',
        self::RETURN_NOT_DEPOSITED => 'The payment is in no deposit that stands, so by the books it never reached the bank. Record its deposit first, or void the payment.',
        self::RETURN_BEFORE_DEPOSIT => 'The bank\'s line is dated before the payment was deposited.',
        self::BANK_RULE_NEEDS_WORDS => 'Give the words the rule looks for in the bank\'s description.',
        self::BANK_RULE_CHOICE => 'Choose one of the choices given.',
        self::BANK_RULE_WRONG_WAY => 'What the rule suggests goes the other way than the money it is for.',
        self::BANK_RULE_TRANSFER_VENDOR => 'A transfer is between your own accounts and has no vendor. Leave the vendor empty.',
        self::BANK_RULE_TWICE => 'Another rule says the same already.',
        self::BANK_RULE_REMOVED => 'This rule was removed. Make it again if you need it.',
        self::BANK_RULES_CHANGED => 'The rules changed since you opened the page: one was made, moved or removed. Look at the list again, then move it.',
        self::UNKNOWN_BANK_RULE => 'The rule that suggested this is not there. Record it by hand.',
        self::BANK_RULE_UNDONE => 'What this rule suggested for this line was undone before. Record it by hand, or choose something else.',
        self::BANK_LINE_UNMATCHED => 'A line of the bank\'s up to the end date is not matched yet. Match it first, or record what it is.',
        self::CLOSING_BALANCE_DIFFERS => 'The bank\'s lines do not come to the closing balance. Look for a line missing here, one brought in twice, or a wrong end date or closing balance.',
        self::END_DATE_NOT_LATER => 'The account is reconciled through that date already. Statements go forward only: give a later end date.',
        self::STATEMENT_NOT_ENDED => 'The end date is after today. Finish a statement once the bank has closed it.',
        self::NOT_THE_LATEST_STATEMENT => 'A later statement of this account is finished. Undo that one first: statements are undone from the latest back.',
        self::PAYABLES_ONLY_THROUGH_BILLS => 'Payables move only through bills, bill payments, vendor credits and their refunds.',
        self::START_DATE_BEFORE_PAYABLES => 'An entry on payables is dated on or after that date. From the payables start date payables move only through bills, bill payments, vendor credits and their refunds, so start after it.',
        self::NO_PAYABLES_START_DATE => 'Set the start date for bills first.',
        self::BEFORE_PAYABLES_START => 'A bill is dated on or after the start date for bills. What was owed before is entered as a carried-in bill.',
        self::NO_PAYABLES_ACCOUNT => 'No account holds the payables role, so the bill has nowhere to post what is owed.',
        self::ACCOUNT_NOT_ALLOWED_ON_BILL => 'A line names an account a bill can\'t go to.',
        self::DUPLICATE_BILL_NUMBER => 'Another bill from this vendor has that number. Check the number, or tick that this is another bill.',
        self::BILL_HAS_APPLICATIONS => 'A payment or a credit is applied to the bill. Take it off or void it first, then void the bill.',
        self::BILL_OTHER_VENDOR => 'A bill chosen is not one of this vendor\'s.',
        self::BILL_VOID => 'The bill is void, so nothing can be applied to it.',
        self::CREDIT_OVER_BILL => 'The credits for a bill can be at most the bill.',
        self::CREDIT_OTHER_VENDOR => 'A credit or a payment chosen is not one of this vendor\'s.',
        self::CREDIT_WAS_REFUNDED => 'The vendor has paid some of it back. Void that refund first.',
        self::DRAWS_NOT_EQUAL_REFUND => 'What the refund is drawn from does not add up to it.',
        self::APPLICATION_ALREADY_RELEASED => 'It was taken off already.',
        self::RELEASE_BEFORE_APPLICATION => 'It is taken off on or after the day it was applied.',
        self::VENDOR_HAS_BALANCE => 'The vendor wasn\'t retired: it is owed something or holds a credit. Settle its bills and its credit, then retire it.',
        self::RUN_NEEDS_A_BILL => 'Tick the bills to pay.',
        self::RUN_PAYS_IN_FULL => 'A payment run pays each bill in full.',
        self::SCHEDULE_CHANGED_ELSEWHERE => 'This schedule was changed since you opened this page. Open it again to see it as it is now, then make your change.',
        self::SCHEDULE_RETIRED => 'The schedule is retired, so it does not change.',
        self::HOW_OFTEN_INVALID => 'Say how often: every so many weeks or months, a whole number from 1 to 99.',
        self::LAST_DATE_BEFORE_FIRST => 'The last date is before the first.',
        self::TIMES_INVALID => 'The number of times is a whole number from 1 to 999. Leave it empty for no end.',
        self::LAST_DATE_AND_TIMES => 'Give a last date or a number of times, not both.',
        self::ANSWERED_DATE_LEFT_OUT => 'A date that is answered already would no longer be a date of this schedule. Give a first date after the last one answered.',
        self::NOT_A_SCHEDULE_DATE => 'That is not one of the schedule\'s dates. Choose a date from what is due.',
        self::DATE_NOT_DUE_YET => 'That date is not due yet. It can be answered from its own day on.',
        self::DATE_ANSWERED => 'That date is answered already.',
        self::ATTEMPT_IS_OVER => 'What this page was opened for is over. Open what is due again, and start from there.',
        self::LINK_NOT_OFFERED => 'This schedule can\'t be answered with an expense that is recorded already. Make its document, or skip the date.',
        self::LINK_DOES_NOT_FIT => 'That expense is not the one: it must have the schedule\'s contact and amount, be dated within 7 days of the date, and not be void.',
        self::LINK_EXPENSE_NAMED => 'That expense answers a schedule\'s date already.',
        self::GOOD_UNTIL_BEFORE_DATE => 'The good-until date is before the estimate\'s date.',
        self::ANSWER_UNKNOWN => 'Choose the answer: accepted, declined or withdrawn.',
        self::ANSWER_BEFORE_ESTIMATE => 'The answer\'s date is before the estimate\'s date.',
        self::ESTIMATE_REPLACED => 'The estimate was replaced already.',
        self::REPLACES_ANOTHER_CONTACTS => 'An estimate that replaces another is for the same contact. For someone else, write a new estimate.',
        self::ESTIMATE_HAS_INVOICED_LINES => 'A line of the estimate is on an invoice or an invoice draft, so it is not replaced. For more work, write a new estimate.',
        self::ESTIMATE_DECLINED_OR_WITHDRAWN => 'The estimate was declined or withdrawn. Record a new answer first.',
        self::NO_LINES_CHOSEN => 'Choose at least one line.',
        self::LINE_TAKEN => 'A line chosen is invoiced already. Leave it out, or tick "Take a line again that is invoiced already".',
        self::UNKNOWN_ESTIMATE_LINE => 'A line chosen is not a line of the estimate.',
        self::COPIED_DRAFT_DISCARDED => 'The invoice draft this form made was discarded. To copy the lines again, open the estimate and choose them there.',
        self::REVERSE_ON_NOT_AFTER_ENTRY => 'The date to reverse on is not after the entry\'s date. Give a later date in "Reverse on", or leave it empty.',
    ];

    /** The fixture's thirteen names. @var list<string> */
    public const FIXTURE = [
        self::FEWER_THAN_TWO_LINES, self::ZERO_AMOUNT, self::UNBALANCED, self::UNKNOWN_ACCOUNT, self::RETIRED_ACCOUNT,
        self::BEFORE_BOOKS_START, self::DATE_IN_CLOSED_BOOKS, self::REVERSAL_BEFORE_ORIGINAL, self::ALREADY_REVERSED,
        self::OPENING_ENTRY_LOCKED, self::NOT_A_MONTH_END, self::REASON_REQUIRED, self::CONTACT_REQUIRED,
    ];

    public static function sentence(string $reason): string
    {
        return self::SENTENCES[$reason] ?? throw new \InvalidArgumentException("\"{$reason}\" is not a refusal reason.");
    }

    /** @return list<string> every name */
    public static function all(): array
    {
        return array_keys(self::SENTENCES);
    }
}
