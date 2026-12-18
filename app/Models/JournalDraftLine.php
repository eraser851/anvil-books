<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line of a journal draft (journal_draft_lines). Any part may still be
 * empty. A line of a posted draft cannot be added, changed or deleted.
 *
 * @property int $id
 * @property int $draft_id
 * @property int $line_no
 * @property int|null $account_id
 * @property int|null $amount_minor
 * @property int|null $contact_id
 * @property string|null $memo
 */
#[Unguarded]
#[Table(name: 'journal_draft_lines', timestamps: false)]
class JournalDraftLine extends Model
{
    protected static function booted(): void
    {
        $refuseWhenPosted = static function (self $line): void {
            $posted = JournalDraft::query()->whereKey($line->draft_id)->value('posted_entry_id');

            if ($posted !== null) {
                throw new LogicException('A posted draft is read-only: its lines cannot be added, changed or deleted.');
            }
        };

        static::creating($refuseWhenPosted);
        static::updating($refuseWhenPosted);
        static::deleting($refuseWhenPosted);
    }

    protected function casts(): array
    {
        return [
            'draft_id' => 'integer',
            'line_no' => 'integer',
            'account_id' => 'integer',
            'amount_minor' => 'integer',
            'contact_id' => 'integer',
        ];
    }

    /** @return BelongsTo<JournalDraft, $this> */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(JournalDraft::class, 'draft_id');
    }
}
