<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a posted entry (ledger_lines). INSERT-ONLY, as its entry is.
 * One signed amount in whole minor units: plus is a debit, minus a credit.
 *
 * @property int $id
 * @property int $entry_id
 * @property int $line_no
 * @property int $account_id
 * @property int $amount_minor
 * @property int|null $contact_id
 * @property string|null $memo
 * @property string $entry_date
 */
#[Unguarded]
#[Table(name: 'ledger_lines', timestamps: false)]
class LedgerLine extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'entry_id' => 'integer',
            'line_no' => 'integer',
            'account_id' => 'integer',
            'amount_minor' => 'integer',
            'contact_id' => 'integer',
        ];
    }

    /** The amount in the install's currency: plus a debit, minus a credit. */
    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<LedgerEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'entry_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }
}
