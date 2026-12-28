<?php

namespace App\Recurring;

use App\Models\Expense;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;

/**
 * One answer to a schedule's date, and what it names now.
 */
final readonly class PastAnswer
{
    /** It answers its date. */
    public const STANDS = 'stands';

    /** The bill or expense it names, or the invoice its draft became, is void. */
    public const VOID = 'void';

    /** The draft it names was discarded. */
    public const DISCARDED = 'discarded';

    /**
     * @param  VendorBill|Expense|InvoiceDraft|JournalDraft|null  $document  null for a skip, and for a draft that was discarded
     * @param  string|null  $label  "Bill 11", "Expense 34", "Invoice draft 17", "Journal draft 112", or the number of the invoice or entry the draft became; null for a skip
     */
    public function __construct(
        public ScheduleOccurrence $occurrence,
        public string $state,
        public VendorBill|Expense|InvoiceDraft|JournalDraft|null $document,
        public ?string $label,
    ) {}

    public function stands(): bool
    {
        return $this->state === self::STANDS;
    }
}
