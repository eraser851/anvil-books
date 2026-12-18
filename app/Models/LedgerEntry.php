<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A posted entry of the ledger (ledger_entries). INSERT-ONLY: once written it
 * is never changed or deleted (see Concerns\InsertOnly); a mistake is
 * corrected by a new entry that reverses it.
 *
 * entry_date is kept as the stored text, 2026-01-31, and compared as text,
 * never through an engine's date functions.
 *
 * @property int $id
 * @property string $number
 * @property string $entry_date
 * @property string $kind
 * @property string $source_type
 * @property int $source_id
 * @property string $source_event
 * @property string $memo
 * @property int|null $reverses_entry_id
 * @property CarbonImmutable $posted_at
 * @property int|null $posted_by
 * @property string $fingerprint
 */
#[Unguarded]
#[Table(name: 'ledger_entries', timestamps: false)]
class LedgerEntry extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'source_id' => 'integer',
            'reverses_entry_id' => 'integer',
            'posted_at' => 'immutable_datetime',
            'posted_by' => 'integer',
        ];
    }

    /** @return HasMany<LedgerLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(LedgerLine::class, 'entry_id')->orderBy('line_no');
    }

    /** The entry this one reverses, if it is a reversal. @return BelongsTo<LedgerEntry, $this> */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    /** The entry that reverses this one, if any. @return HasOne<LedgerEntry, $this> */
    public function reversedBy(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_entry_id');
    }
}
