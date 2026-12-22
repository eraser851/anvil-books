<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money moved between two of the business's own bank or card accounts
 * (transfers): savings to checking, or paying the card from checking. It is
 * not an expense: it has no vendor and no lines. INSERT-ONLY: a transfer
 * recorded by mistake is voided.
 *
 * @property int $id
 * @property string $transfer_date
 * @property int $from_account_id
 * @property int $to_account_id
 * @property int $amount_minor
 * @property string|null $reference
 * @property string|null $memo
 * @property int $entry_id
 * @property string $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'transfers', timestamps: false)]
class Transfer extends Model
{
    use InsertOnly;

    /** What a void or a receipt calls a transfer (their document_type), and its entry's source and kind. */
    public const DOCUMENT_TYPE = 'transfer';

    protected function casts(): array
    {
        return [
            'from_account_id' => 'integer',
            'to_account_id' => 'integer',
            'amount_minor' => 'integer',
            'entry_id' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** "Transfer 3": what it is known by. */
    public function label(): string
    {
        return "Transfer {$this->id}";
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function fromAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'from_account_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'to_account_id');
    }

    /** @return BelongsTo<LedgerEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'entry_id');
    }
}
