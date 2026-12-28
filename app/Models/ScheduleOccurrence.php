<?php

namespace App\Models;

use App\Journal\JournalDrafts;
use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The answer to one due date of a schedule (schedule_occurrences): a document
 * was made from it, one recorded already is the one, or it was skipped.
 * INSERT-ONLY: a date whose document was voided, or whose draft was discarded,
 * is answered again by a new row with the next attempt. Whether an answer still
 * stands is App\Recurring\Answers' to say.
 *
 * @property int $id
 * @property int $schedule_id
 * @property string $due_date the schedule's own date, whatever date the document has
 * @property int $attempt from 1
 * @property string $answer
 * @property string|null $document_type NULL only when skipped
 * @property int|null $document_id
 * @property string|null $reason why it was skipped, if said
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'schedule_occurrences', timestamps: false)]
class ScheduleOccurrence extends Model
{
    use InsertOnly;

    public const MADE = 'made';

    public const LINKED = 'linked';

    public const SKIPPED = 'skipped';

    /** What an answer calls the draft of an invoice; of a journal entry it is JournalDrafts::SOURCE_TYPE. */
    public const INVOICE_DRAFT = 'invoice_draft';

    /** What an answer may name: a bill or an expense itself, an invoice or a journal entry by its draft. */
    public const DOCUMENT_TYPES = [VendorBill::DOCUMENT_TYPE, Expense::DOCUMENT_TYPE, self::INVOICE_DRAFT, JournalDrafts::SOURCE_TYPE];

    protected function casts(): array
    {
        return [
            'schedule_id' => 'integer',
            'attempt' => 'integer',
            'document_id' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Schedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class, 'schedule_id');
    }
}
