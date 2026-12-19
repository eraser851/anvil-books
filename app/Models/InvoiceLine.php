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
 * One line of an issued invoice (invoice_lines). INSERT-ONLY, as its invoice
 * is. It keeps its own copy of what its item said; item_id is kept as a
 * plain number. quantity is text with four places ("2.2500").
 *
 * @property int $id
 * @property int $invoice_id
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
#[Table(name: 'invoice_lines', timestamps: false)]
class InvoiceLine extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'invoice_id' => 'integer',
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

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }
}
