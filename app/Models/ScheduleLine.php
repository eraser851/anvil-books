<?php

namespace App\Models;

use App\Models\Casts\QuantityCast;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line a schedule fills in (schedule_lines). An invoice's has an item, a
 * description, a quantity, a unit price and whether it is taxable; any other
 * has an amount and a memo, and a journal entry's may name a contact. A
 * quantity, a price or an amount left empty is asked for each time.
 *
 * @property int $id
 * @property int $schedule_id
 * @property int $line_no
 * @property int|null $item_id
 * @property int $account_id
 * @property int|null $contact_id
 * @property string|null $description
 * @property string|null $quantity
 * @property int|null $unit_price_minor
 * @property int|null $amount_minor
 * @property bool $taxable
 * @property string|null $memo
 */
#[Unguarded]
#[Table(name: 'schedule_lines', timestamps: false)]
class ScheduleLine extends Model
{
    protected function casts(): array
    {
        return [
            'schedule_id' => 'integer',
            'line_no' => 'integer',
            'item_id' => 'integer',
            'account_id' => 'integer',
            'contact_id' => 'integer',
            'quantity' => QuantityCast::class,
            'unit_price_minor' => 'integer',
            'amount_minor' => 'integer',
            'taxable' => 'boolean',
        ];
    }

    /** @return BelongsTo<Schedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class, 'schedule_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
