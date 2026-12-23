<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a bank's statement (bank_lines), kept as the bank wrote it: its
 * date, amount, words, check number and the bank's own id. It is evidence, not
 * an entry, and moves no balance. INSERT-ONLY. The amount carries the ledger's
 * sign: plus is money into a bank account, or paid to a card.
 *
 * @property int $id
 * @property int $bank_import_id
 * @property int $account_id
 * @property string $line_date
 * @property int $amount_minor
 * @property string $description
 * @property string|null $memo
 * @property string|null $check_number
 * @property string|null $fitid
 * @property string $identity
 * @property int $ordinal
 * @property string|null $flag
 */
#[Unguarded]
#[Table(name: 'bank_lines', timestamps: false)]
class BankLine extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'bank_import_id' => 'integer',
            'account_id' => 'integer',
            'amount_minor' => 'integer',
            'ordinal' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<BankImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(BankImport::class, 'bank_import_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
