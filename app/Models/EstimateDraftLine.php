<?php

namespace App\Models;

use App\Models\Casts\QuantityCast;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line of an estimate draft (estimate_draft_lines). Any part but taxable
 * may still be empty; issuing demands the rest. quantity is read as text
 * ("2.2500"), never as a float. A line of an issued draft cannot be added,
 * changed or deleted.
 *
 * @property int $id
 * @property int $draft_id
 * @property int $line_no
 * @property int|null $item_id
 * @property string|null $description
 * @property string|null $quantity
 * @property int|null $unit_price_minor
 * @property int|null $account_id
 * @property bool $taxable
 */
#[Unguarded]
#[Table(name: 'estimate_draft_lines', timestamps: false)]
class EstimateDraftLine extends Model
{
    protected static function booted(): void
    {
        $refuseWhenIssued = static function (self $line): void {
            $issued = EstimateDraft::query()->whereKey($line->draft_id)->value('issued_estimate_id');

            if ($issued !== null) {
                throw new LogicException('An issued draft is read-only: its lines cannot be added, changed or deleted.');
            }
        };

        static::creating($refuseWhenIssued);
        static::updating($refuseWhenIssued);
        static::deleting($refuseWhenIssued);
    }

    protected function casts(): array
    {
        return [
            'draft_id' => 'integer',
            'line_no' => 'integer',
            'item_id' => 'integer',
            'quantity' => QuantityCast::class,
            'unit_price_minor' => 'integer',
            'account_id' => 'integer',
            'taxable' => 'boolean',
        ];
    }

    /** @return BelongsTo<EstimateDraft, $this> */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(EstimateDraft::class, 'draft_id');
    }
}
