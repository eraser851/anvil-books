<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a vendor's bill (vendor_bill_lines): an account and an amount.
 * INSERT-ONLY, as its bill is. An amount below zero is a discount on the same
 * bill; an amount is never zero.
 *
 * @property int $id
 * @property int $vendor_bill_id
 * @property int $line_no
 * @property int $account_id
 * @property int $amount_minor
 * @property string|null $memo
 */
#[Unguarded]
#[Table(name: 'vendor_bill_lines', timestamps: false)]
class VendorBillLine extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'vendor_bill_id' => 'integer',
            'line_no' => 'integer',
            'account_id' => 'integer',
            'amount_minor' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<VendorBill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(VendorBill::class, 'vendor_bill_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
