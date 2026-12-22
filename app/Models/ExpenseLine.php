<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an expense, a vendor refund or a sales tax payment
 * (expense_lines): an account and an amount. INSERT-ONLY, as its expense is.
 * An amount below zero is a discount or a credit on the same payment; an
 * amount is never zero.
 *
 * @property int $id
 * @property int $expense_id
 * @property int $line_no
 * @property int $account_id
 * @property int $amount_minor
 * @property string|null $memo
 */
#[Unguarded]
#[Table(name: 'expense_lines', timestamps: false)]
class ExpenseLine extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'expense_id' => 'integer',
            'line_no' => 'integer',
            'account_id' => 'integer',
            'amount_minor' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<Expense, $this> */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class, 'expense_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
