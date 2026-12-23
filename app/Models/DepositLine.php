<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a deposit (deposit_lines): a customer's payment out of undeposited
 * funds, or an amount on another account, below zero for a fee. INSERT-ONLY.
 *
 * @property int $id
 * @property int $deposit_id
 * @property int $line_no
 * @property int|null $customer_payment_id
 * @property int $account_id
 * @property int $amount_minor
 * @property string|null $memo
 */
#[Unguarded]
#[Table(name: 'deposit_lines', timestamps: false)]
class DepositLine extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'deposit_id' => 'integer',
            'line_no' => 'integer',
            'customer_payment_id' => 'integer',
            'account_id' => 'integer',
            'amount_minor' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<Deposit, $this> */
    public function deposit(): BelongsTo
    {
        return $this->belongsTo(Deposit::class, 'deposit_id');
    }

    /** @return BelongsTo<CustomerPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(CustomerPayment::class, 'customer_payment_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
