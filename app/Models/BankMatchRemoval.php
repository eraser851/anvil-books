<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A match taken off (bank_match_removals), with a reason when the match made the
 * document. INSERT-ONLY, one per match; the match's rows stay.
 *
 * @property int $id
 * @property int $bank_match_id
 * @property string|null $reason
 * @property CarbonImmutable $removed_at
 * @property int|null $removed_by
 */
#[Unguarded]
#[Table(name: 'bank_match_removals', timestamps: false)]
class BankMatchRemoval extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'bank_match_id' => 'integer',
            'removed_at' => 'immutable_datetime',
            'removed_by' => 'integer',
        ];
    }

    /** @return BelongsTo<BankMatch, $this> */
    public function match(): BelongsTo
    {
        return $this->belongsTo(BankMatch::class, 'bank_match_id');
    }
}
