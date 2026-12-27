<?php

namespace App\Bills;

use App\Expenses\Expenses;
use App\Expenses\SalesTaxPayments;
use App\Expenses\VendorRefunds;
use App\Ledger\Dates;
use App\Ledger\PostingCheck;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Reversal;
use App\Models\BillPayment;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use App\Opening\OpeningEntry;

/**
 * From the payables start date payables move only through the documents of
 * bills (the bills plan's section E), the twin of
 * App\Invoicing\ReceivablesOnlyThroughDocuments: an entry dated on or after it
 * with a line on the payables account is refused
 * (payables_only_through_bills), and the sentence says what to do instead,
 * unless it comes from one of these. Registered with the ledger's posting
 * checks from the service provider, so Posting runs it with its own rules,
 * under the ledger's lock.
 *
 * Allowed, whatever their date:
 *  - a document of bills, by its source type: a bill or a vendor credit
 *    recorded, a bill payment made, a vendor's refund of its credit;
 *  - a reversal (source "ledger_entry"): every void is one, and so is the
 *    reversal of an entry dated before the start date, which posted to
 *    payables when that was allowed. No other entry dated on or after the
 *    start date can hold a payables line (this check refused it, and the start
 *    date cannot be set on or before a payables line already posted);
 *  - the opening entry (kind "opening").
 *
 * Refused from the start date: a journal entry, an expense, a vendor refund, a
 * sales tax payment, and an entry of any other source not named above. Before
 * the start date, and while none is set, nothing here refuses: a bill can be
 * kept with a journal entry and paid with an expense, as before.
 */
final class PayablesOnlyThroughBills implements PostingCheck
{
    /** The source types whose entries may post to payables from the start date. */
    public const DOCUMENT_SOURCES = [
        VendorBill::DOCUMENT_TYPE,
        VendorCredit::DOCUMENT_TYPE,
        BillPayment::DOCUMENT_TYPE,
        VendorCreditRefund::DOCUMENT_TYPE,
        Reversal::SOURCE_TYPE,
    ];

    /** The documents whose entry starts with the money account, so their own first line is the entry's second. */
    private const MONEY_FIRST = [Expenses::SOURCE_TYPE, VendorRefunds::SOURCE_TYPE, SalesTaxPayments::SOURCE_TYPE];

    public function __construct(private readonly PayablesSettings $settings) {}

    public function check(PostingContext $context): array
    {
        $entry = $context->entry;

        if ($entry->kind === OpeningEntry::KIND || in_array($entry->source->type, self::DOCUMENT_SOURCES, true)) {
            return [];
        }

        $payablesLine = null;

        foreach ($entry->lines as $index => $line) {
            if (($context->accounts[$index] ?? null)?->role === 'payables') {
                $payablesLine = $index;

                break;
            }
        }

        if ($payablesLine === null) {
            return [];
        }

        $start = $this->settings->startDate(locking: true);

        if ($start === null || $entry->date < $start) {
            return [];
        }

        $account = $context->accounts[$payablesLine];
        $line = $entry->lines[$payablesLine];
        $vendor = $line->contactId === null ? null : ($context->contacts[$line->contactId] ?? null)?->name;
        $of = $vendor === null ? '' : " of {$vendor}";

        [$what, $instead] = match ($entry->source->type) {
            Expenses::SOURCE_TYPE => ['an expense', "record a payment of a bill{$of}"],
            VendorRefunds::SOURCE_TYPE => ['a vendor refund', "record a refund of a vendor credit{$of}"],
            SalesTaxPayments::SOURCE_TYPE => ['a sales tax payment', "record a payment of a bill{$of}"],
            default => ['a journal entry', $line->amountMinor < 0 ? "record a bill{$of}" : "record a bill payment or a vendor credit{$of}"],
        };

        return [Refusal::of(Reasons::PAYABLES_ONLY_THROUGH_BILLS, sprintf(
            '%s From %s %s can\'t post to %s %s: %s instead.',
            Reasons::sentence(Reasons::PAYABLES_ONLY_THROUGH_BILLS),
            Dates::words($start),
            $what,
            $account->code,
            $account->name,
            $instead,
        ), self::formLine($context, $payablesLine))];
    }

    /**
     * The line as its own form numbers it: a journal entry's lines are the
     * entry's; an expense's, a refund's and a tax payment's come after the
     * money account's, and a tax payment's other lines after the tax too.
     */
    private static function formLine(PostingContext $context, int $index): int
    {
        if (! in_array($context->entry->source->type, self::MONEY_FIRST, true)) {
            return PostingContext::lineNo($index);
        }

        $tax = $context->entry->source->type === SalesTaxPayments::SOURCE_TYPE && ($context->accounts[1] ?? null)?->role === 'sales_tax_payable';

        return $index - ($tax ? 1 : 0);
    }
}
