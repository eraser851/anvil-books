<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bank start taken off (bank_start_removals), with an optional reason.
 * INSERT-ONLY, one per start; the start's rows stay.
 *
 * @property int $id
 * @property int $bank_start_id
 * @property string|null $reason
 * @property CarbonImmutable $removed_at
 * @property int|null $removed_by
 */
#[Unguarded]
#[Table(name: 'bank_start_removals', timestamps: false)]
class BankStartRemoval extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'bank_start_id' => 'integer',
            'removed_at' => 'immutable_datetime',
            'removed_by' => 'integer',
        ];
    }

    /** @return BelongsTo<BankStart, $this> */
    public function start(): BelongsTo
    {
        return $this->belongsTo(BankStart::class, 'bank_start_id');
    }
}
