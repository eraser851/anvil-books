<?php

namespace App\Invoicing;

use App\Ledger\Dates;
use App\Ledger\PostingCheck;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Reversal;
use App\Opening\OpeningEntry;

/**
 * From the invoicing start date receivables move only through invoicing's
 * documents (the invoicing plan's sections G and J, V16): an entry dated on
 * or after it with a line on the receivables account is refused
 * (journal_to_receivables, "Receivables move only through invoices, credit
 * notes, payments, refunds and write-offs"), unless it comes from one of
 * these. Registered with the ledger's posting checks from the service
 * provider, so Posting runs it with its own rules, under the ledger's lock.
 *
 * Allowed, whatever their date:
 *  - an invoicing document's entry, by its source type: an invoice issued, a
 *    credit note issued, a customer payment received, a refund paid, a
 *    write-off (each service's SOURCE_TYPE);
 *  - a reversal (source "ledger_entry"): every void and undo of a document
 *    is one, and so is the reversal of a journal entry dated before the start
 *    date, which posted to receivables when that was allowed. No journal
 *    entry dated on or after the start date can hold a receivables line (this
 *    check refused it, and the start date cannot be set on or before a
 *    receivables line already posted), so no reversal lets a journal entry's
 *    receivables in by the back door;
 *  - the opening entry (kind "opening"), as in 0.6.
 *
 * Refused from the start date: a journal entry (source "journal_draft") and
 * an entry of any other source not named above, so a later way of posting
 * stays off receivables until it is added here. Before the start date, and
 * while none is set, nothing here refuses: entries post as in 0.6.
 */
final class ReceivablesOnlyThroughDocuments implements PostingCheck
{
    /** The source types whose entries may post to receivables from the start date. */
    public const DOCUMENT_SOURCES = [
        Invoices::SOURCE_TYPE,
        CreditNotes::SOURCE_TYPE,
        CustomerPayments::SOURCE_TYPE,
        CustomerRefunds::SOURCE_TYPE,
        WriteOffs::SOURCE_TYPE,
        Reversal::SOURCE_TYPE,
    ];

    public function __construct(private readonly InvoicingSettings $settings) {}

    public function check(PostingContext $context): array
    {
        $entry = $context->entry;

        if ($entry->kind === OpeningEntry::KIND || in_array($entry->source->type, self::DOCUMENT_SOURCES, true)) {
            return [];
        }

        $receivablesLine = null;

        foreach ($entry->lines as $index => $line) {
            if (($context->accounts[$index] ?? null)?->role === 'receivables') {
                $receivablesLine = $index;

                break;
            }
        }

        if ($receivablesLine === null) {
            return [];
        }

        $start = $this->settings->startDate(locking: true);

        if ($start === null || $entry->date < $start) {
            return [];
        }

        $account = $context->accounts[$receivablesLine];
        $contactId = $entry->lines[$receivablesLine]->contactId;
        $customer = $contactId === null ? null : ($context->contacts[$contactId] ?? null)?->name;

        // As the mockup words it (BM126): "... can't post to 1200 Accounts receivable: write an invoice for Westbrook Community Choir instead."
        return [Refusal::of(Reasons::JOURNAL_TO_RECEIVABLES, sprintf(
            '%s From %s a journal entry can\'t post to %s %s: %s instead.',
            Reasons::sentence(Reasons::JOURNAL_TO_RECEIVABLES),
            Dates::words($start),
            $account->code,
            $account->name,
            $customer === null ? 'write an invoice, a credit note, a payment, a refund or a write-off' : "write an invoice for {$customer}",
        ), PostingContext::lineNo($receivablesLine))];
    }
}
