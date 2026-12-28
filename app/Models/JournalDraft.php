<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A journal entry being written (journal_drafts). It may be incomplete; only
 * posting demands that it balance. Once posted, posted_entry_id names its
 * entry and the draft stays as the entry's source, read-only: changing or
 * deleting a posted draft throws. Marking a draft posted is the last change it
 * takes.
 *
 * @property int $id
 * @property string|null $entry_date
 * @property string|null $memo
 * @property int $version
 * @property int|null $posted_entry_id
 * @property int|null $created_by
 * @property int|null $copied_from_entry_id the posted entry this draft was copied from, if any
 * @property string|null $reverse_on the date the entry is turned around again, if it is: posting then writes the entry and its reversal
 */
#[Unguarded]
#[Table(name: 'journal_drafts')]
class JournalDraft extends Model
{
    protected static function booted(): void
    {
        static::updating(static function (self $draft): void {
            if ($draft->getOriginal('posted_entry_id') !== null) {
                throw new LogicException('A posted draft is read-only: it is the source of its entry.');
            }
        });

        static::deleting(static function (self $draft): void {
            if ($draft->getOriginal('posted_entry_id') !== null) {
                throw new LogicException('A posted draft is never deleted: it is the source of its entry.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'posted_entry_id' => 'integer',
            'created_by' => 'integer',
            'copied_from_entry_id' => 'integer',
        ];
    }

    public function isPosted(): bool
    {
        return $this->getOriginal('posted_entry_id') !== null;
    }

    /** @return HasMany<JournalDraftLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalDraftLine::class, 'draft_id')->orderBy('line_no');
    }

    /** The posted entry this draft was copied from. @return BelongsTo<LedgerEntry, $this> */
    public function copiedFrom(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'copied_from_entry_id');
    }

    /** @return BelongsTo<LedgerEntry, $this> */
    public function postedEntry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'posted_entry_id');
    }
}
