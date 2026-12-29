<?php

namespace App\Estimates;

use App\Ledger\Dates;
use App\Models\DocumentVoid;
use App\Models\EstimateInvoicing;
use App\Models\Invoice;

/**
 * One place a line of an estimate went (LinePlaces): an invoice draft, or the
 * invoice it became, with that invoice's void if it has one. A place counts
 * until then; a void one is only told of.
 */
final readonly class LinePlace
{
    public function __construct(
        /** The row that says the line was copied. */
        public EstimateInvoicing $copied,
        /** The draft it is or was on. On an earlier day it may have been discarded since. */
        public int $draftId,
        /** The day that draft was made, on the install's clock. */
        public string $madeOn,
        /** The invoice the draft became, if it was issued. */
        public ?Invoice $invoice,
        public ?DocumentVoid $void,
    ) {}

    /** Whether the line counts as invoiced because of it. */
    public function stands(): bool
    {
        return $this->void === null;
    }

    /** "INV-1062", or "an invoice draft of February 11, 2028". */
    public function words(): string
    {
        return $this->invoice === null ? 'an invoice draft of '.Dates::words($this->madeOn) : $this->invoice->number;
    }
}
