<?php

namespace App\Models;

use Anvil\Core\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something the business sells (items): a name, an optional description, a
 * unit price in whole minor units (0 for one priced each time), the income
 * account its lines go to, and whether it is taxable. A line copies the item
 * when it is added, so a change here never changes a document. Written only
 * through App\Invoicing\Items.
 *
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property int $unit_price_minor
 * @property int $account_id
 * @property bool $taxable
 * @property CarbonImmutable|null $retired_at
 */
#[Unguarded]
#[Table(name: 'items')]
class Item extends Model
{
    protected function casts(): array
    {
        return [
            'unit_price_minor' => 'integer',
            'account_id' => 'integer',
            'taxable' => 'boolean',
            'retired_at' => 'immutable_datetime',
        ];
    }

    public function unitPrice(): Money
    {
        return Money::ofMinor($this->unit_price_minor);
    }

    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
