<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a vendor's credit (vendor_credit_lines): an account and an amount.
 * INSERT-ONLY, as its credit is. An amount below zero gives back less on the same
 * credit; an amount is never zero.
 *
 * @property int $id
 * @property int $vendor_credit_id
 * @property int $line_no
 * @property int $account_id
 * @property int $amount_minor
 * @property string|null $memo
 */
#[Unguarded]
#[Table(name: 'vendor_credit_lines', timestamps: false)]
class VendorCreditLine extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'vendor_credit_id' => 'integer',
            'line_no' => 'integer',
            'account_id' => 'integer',
            'amount_minor' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<VendorCredit, $this> */
    public function credit(): BelongsTo
    {
        return $this->belongsTo(VendorCredit::class, 'vendor_credit_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
