<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a match (bank_match_lines): a bank line, a money line, or an item
 * of the bank start, exactly one of the three, with its amount. INSERT-ONLY.
 *
 * @property int $id
 * @property int $bank_match_id
 * @property int|null $bank_line_id
 * @property int|null $ledger_line_id
 * @property int|null $start_item_id
 * @property int $amount_minor
 */
#[Unguarded]
#[Table(name: 'bank_match_lines', timestamps: false)]
class BankMatchLine extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'bank_match_id' => 'integer',
            'bank_line_id' => 'integer',
            'ledger_line_id' => 'integer',
            'start_item_id' => 'integer',
            'amount_minor' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<BankMatch, $this> */
    public function match(): BelongsTo
    {
        return $this->belongsTo(BankMatch::class, 'bank_match_id');
    }

    /** @return BelongsTo<BankLine, $this> */
    public function bankLine(): BelongsTo
    {
        return $this->belongsTo(BankLine::class, 'bank_line_id');
    }

    /** @return BelongsTo<LedgerLine, $this> */
    public function ledgerLine(): BelongsTo
    {
        return $this->belongsTo(LedgerLine::class, 'ledger_line_id');
    }

    /** @return BelongsTo<BankStartItem, $this> */
    public function startItem(): BelongsTo
    {
        return $this->belongsTo(BankStartItem::class, 'start_item_id');
    }
}
