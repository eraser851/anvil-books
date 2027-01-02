<?php

namespace App\Checks;

use App\Bills\BillsCheck;
use App\Expenses\ReceiptFault;
use App\History\Values;
use App\Invoicing\StoredDocumentFault;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Recurring\SchedulesCheck;

/**
 * The owner's words for what the check of stored documents and files finds:
 * THE place for a new fault's words (a test fails for a code without any).
 *
 * A fault is said after the name of what it is about ("INV-1062: its stored PDF
 * has changed since it was issued."); one about nothing that can be named is a
 * sentence of its own. Each has to be true of every way its check finds the
 * code. What the command prints is for whoever looks after the install, and is
 * the checks' own.
 */
final class FaultWords
{
    /** The codes that say something of a file, and nothing of the records. */
    public const OF_FILES = [StoredDocumentFault::MISSING, StoredDocumentFault::CHANGED, ReceiptFault::MISSING, ReceiptFault::CHANGED];

    /** Said of a fault a later version kept, or one a check names and nobody gave words to. */
    private const NEUTRAL = ['a problem was found that this version has no words for.', 'A problem was found that this version has no words for.'];

    /** code => what is said after the name, and what is said when there is no name. {line}, {date} and {file} are the fault's own. */
    private const WORDS = [
        // Invoices, credit notes and estimates.
        StoredDocumentFault::MISSING => ['its stored PDF is missing.', 'A stored PDF is missing.'],
        StoredDocumentFault::CHANGED => ['its stored PDF has changed since it was issued.', 'A stored PDF has changed since it was issued.'],
        'totals_differ' => ['its total does not agree with its lines.', 'The total of a document does not agree with its lines.'],
        'line_amount_differs' => ['the amount of line {line} is not its quantity times its price.', 'The amount of a line is not its quantity times its price.'],

        // Attached files.
        ReceiptFault::MISSING => ['its attached file {file} is missing.', 'The attached file {file} is missing, and so is what it was attached to.'],
        ReceiptFault::CHANGED => ['its attached file {file} has changed since it was added.', 'The attached file {file} has changed since it was added, and what it was attached to is missing.'],

        // Bills, their payments and vendor credits.
        BillsCheck::ENTRY_DIFFERS => ['it does not agree with its journal entry, or has none.', 'A bill, payment or credit does not agree with its journal entry, or has none.'],
        BillsCheck::VOID_DIFFERS => ['its void does not agree with its journal entries.', 'A void does not agree with its journal entries.'],
        BillsCheck::APPLICATION_DIFFERS => ['what it was used for does not fit it.', 'A payment or credit is recorded as used on a bill, and neither of the two is there.'],
        BillsCheck::APPLIED_OVER_BILL => ['what was paid and credited on it does not fit its total, or it is void and some of that still stands.', 'What was paid and credited on a bill does not fit its total.'],
        BillsCheck::APPLIED_OVER_SOURCE => ['what was used of it does not fit its amount, or it is void and some of that still stands.', 'What was used of a payment or credit does not fit its amount.'],
        BillsCheck::DRAWS_DIFFER => ['it does not agree with the credit it was paid from.', 'Credit was drawn for a refund that is not there.'],
        BillsCheck::CREDITS_OVER_BILL => ['the vendor credits for it come to more than the bill.', 'The vendor credits for a bill come to more than the bill.'],
        BillsCheck::PAYABLES_DIFFER => ['what accounts payable holds for this vendor does not agree with their bills, payments and credits.', 'Accounts payable holds an amount for no known vendor, or one that is no longer there.'],

        // Schedules.
        SchedulesCheck::ANSWER_DIFFERS => ['what was recorded for {date} does not fit the schedule.', 'What was recorded for {date} belongs to a schedule that is not there.'],
        SchedulesCheck::DOCUMENT_MISSING => ['what was recorded for {date} is missing.', 'What a schedule recorded for {date} is missing.'],
        SchedulesCheck::ATTEMPTS_DIFFER => ['the records for {date} are out of order.', 'The records of a schedule for {date} are out of order.'],
        SchedulesCheck::ANSWERED_TWICE => ['it is the answer to more than one date of your schedules.', 'A document is the answer to more than one date of your schedules.'],

        // Estimates.
        'no_draft' => ['the draft it was issued from is missing.', 'The draft an estimate was issued from is missing.'],
        'replaced_twice' => ['it was replaced by more than one estimate.', 'An estimate that is missing was replaced by more than one other.'],
        'replacement_differs' => ['the estimate it replaces is missing, or is for someone else.', 'An estimate replaces one that is missing or for someone else.'],
        'answer_without_estimate' => ['an answer to it is recorded, and the estimate is missing.', 'An answer is recorded to an estimate that is missing.'],
        'answer_before_estimate' => ['an answer to it has a date before its own.', 'An answer has a date before its estimate\'s.'],
        'answer_after_replacement' => ['an answer to it was recorded after another estimate replaced it.', 'An answer was recorded after its estimate was replaced.'],
        'invoicing_without_line' => ['a line copied from it to an invoice is missing.', 'A line was copied to an invoice from an estimate line that is missing.'],
        'line_counted_twice' => ['line {line} is on more invoices or drafts than it was copied to.', 'A line of an estimate is on more invoices or drafts than it was copied to.'],
        'replaced_once_invoiced' => ['line {line} is on an invoice or a draft, and the estimate was replaced.', 'A line of an estimate that was replaced is on an invoice or a draft.'],
        'customer_by_no_invoice' => ['the invoice that made them a customer is missing, or is for someone else.', 'The invoice that made a contact a customer is missing, or is for someone else.'],
        'number_repeated' => ['its number was used before, or is out of order.', 'The number of an estimate was used before, or is out of order.'],
        'number_left_out' => ['the estimate with the number before it is missing.', 'An estimate number was left out.'],
        'next_number_used' => ['its number is the next one to be given, and is used already.', 'The next estimate would get a number that is used already.'],
    ];

    /** Where one code is found in two kinds of thing that need their own words. */
    private const OF_A_KIND = [
        BillsCheck::APPLICATION_DIFFERS => [VendorBill::DOCUMENT_TYPE => 'a payment or credit recorded on it does not fit it, or is missing.'],
        BillsCheck::CREDITS_OVER_BILL => [VendorCredit::DOCUMENT_TYPE => 'it is for a bill of another vendor.'],
    ];

    public static function has(string $code): bool
    {
        return isset(self::WORDS[$code]);
    }

    /** What is said after the name of what the fault is about, or the whole sentence when it has none. */
    public static function of(Values $fault): string
    {
        $code = (string) $fault->raw('code');
        $fault->leave('code', 'type', 'id', 'name', 'line', 'unreadable');
        $named = self::name($fault) !== '';
        $date = $fault->date('date');
        $file = $fault->bankText('file');

        if (in_array($code, [StoredDocumentFault::CHANGED, ReceiptFault::CHANGED], true) && $fault->raw('unreadable') === true) {
            $words = $code === StoredDocumentFault::CHANGED
                ? ['its stored PDF could not be read, so it was not checked.', 'A stored PDF could not be read, so it was not checked.']
                : ['its attached file {file} could not be read, so it was not checked.', 'The attached file {file} could not be read, so it was not checked.'];
        } else {
            $words = self::WORDS[$code] ?? self::NEUTRAL;
            $words[0] = self::OF_A_KIND[$code][(string) $fault->raw('type')] ?? $words[0];
        }

        return strtr($words[$named ? 0 : 1], ['{line}' => (string) $fault->whole('line'), '{date}' => $date === '' ? 'a date' : $date, '{file}' => $file]);
    }

    /** The name of what the fault is about, as its own page is titled; nothing when there is none. */
    public static function name(Values $fault): string
    {
        return $fault->text('name');
    }

    /** "INV-1062: its stored PDF has changed since it was issued." */
    public static function sentence(Values $fault): string
    {
        $name = self::name($fault);

        return ($name === '' ? '' : "{$name}: ").self::of($fault);
    }
}
