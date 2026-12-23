<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something the bank had not shown on the date of a bank start
 * (bank_start_items): one of the account's money lines, ticked, or an old item
 * from before the books began, typed with its date, number and amount; never
 * both. INSERT-ONLY. In a match it stands for its money line (ruling R12).
 *
 * @property int $id
 * @property int $bank_start_id
 * @property int|null $ledger_line_id
 * @property string|null $old_date
 * @property string|null $old_number
 * @property int $amount_minor
 */
#[Unguarded]
#[Table(name: 'bank_start_items', timestamps: false)]
class BankStartItem extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'bank_start_id' => 'integer',
            'ledger_line_id' => 'integer',
            'amount_minor' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<BankStart, $this> */
    public function start(): BelongsTo
    {
        return $this->belongsTo(BankStart::class, 'bank_start_id');
    }

    /** @return BelongsTo<LedgerLine, $this> */
    public function ledgerLine(): BelongsTo
    {
        return $this->belongsTo(LedgerLine::class, 'ledger_line_id');
    }
}
