<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A receipt taken off its document (receipt_removals), with an optional
 * reason. INSERT-ONLY, one per receipt; the receipt's row and its file stay.
 *
 * @property int $id
 * @property int $receipt_id
 * @property string|null $reason
 * @property string $request_key
 * @property CarbonImmutable $removed_at
 * @property int|null $removed_by
 */
#[Unguarded]
#[Table(name: 'receipt_removals', timestamps: false)]
class ReceiptRemoval extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'receipt_id' => 'integer',
            'removed_at' => 'immutable_datetime',
            'removed_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Receipt, $this> */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class, 'receipt_id');
    }
}
