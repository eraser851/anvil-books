<?php

namespace App\Estimates;

use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateInvoicing;
use App\Models\InvoiceDraft;

/**
 * What invoicing asks of estimates: whether an invoice draft was copied from
 * one, and whether issuing it makes its contact a customer (R214). It only
 * reads, and depends on no service, so invoicing can ask it.
 */
final class CopiedDrafts
{
    /** The estimate the draft's lines were copied from, or null for any other draft. */
    public function estimateOf(InvoiceDraft $draft): ?Estimate
    {
        $copied = $draft->form_key === null ? null : EstimateInvoicing::query()->with('line.estimate')->where('invoice_draft_id', $draft->id)->orderBy('id')->get()
            ->first(static fn (EstimateInvoicing $row): bool => $row->isTo($draft));

        return $copied?->line->estimate;
    }

    /**
     * Whether issuing the draft makes its contact a customer: the contact is
     * not one yet, and the draft was copied from an estimate of theirs. For a
     * customer nothing is read.
     *
     * The reads are plain. The rows are insert-only and were written with the
     * draft, so they need no lock; one on the draft's place in the index would
     * stop another copy that holds the ledger. Inside a transaction, ask only
     * once the ledger is held (App\Invoicing\DocumentIds::next() says why).
     */
    public function makesACustomer(InvoiceDraft $draft, ?Contact $contact): bool
    {
        return $contact !== null && ! $contact->is_customer && $this->estimateOf($draft)?->contact_id === $contact->id;
    }
}
