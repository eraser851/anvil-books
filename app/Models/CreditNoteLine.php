<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Casts\QuantityCast;
use App\Models\Concerns\InsertOnly;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an issued credit note (credit_note_lines). INSERT-ONLY, as an
 * invoice's line is, and shaped the same way.
 *
 * @property int $id
 * @property int $credit_note_id
 * @property int $line_no
 * @property int|null $item_id
 * @property string $description
 * @property string $quantity
 * @property int $unit_price_minor
 * @property int $amount_minor
 * @property int $account_id
 * @property bool $taxable
 */
#[Unguarded]
#[Table(name: 'credit_note_lines', timestamps: false)]
class CreditNoteLine extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'credit_note_id' => 'integer',
            'line_no' => 'integer',
            'item_id' => 'integer',
            'quantity' => QuantityCast::class,
            'unit_price_minor' => 'integer',
            'amount_minor' => 'integer',
            'account_id' => 'integer',
            'taxable' => 'boolean',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<CreditNote, $this> */
    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(CreditNote::class, 'credit_note_id');
    }
}
