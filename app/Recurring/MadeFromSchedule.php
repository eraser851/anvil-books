<?php

namespace App\Recurring;

use App\Models\Expense;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;

/**
 * What making a schedule's date gave: the document, and the answer that names
 * it. The same form sent again gives the first ones back, and then the
 * document's wasRecentlyCreated is false.
 */
final readonly class MadeFromSchedule
{
    public function __construct(
        public VendorBill|Expense|InvoiceDraft|JournalDraft $document,
        public ScheduleOccurrence $occurrence,
    ) {}
}
