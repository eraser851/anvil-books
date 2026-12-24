<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money paid into the bank as one amount (deposits): the undeposited payments
 * it holds and any other lines; or, with the kind "return", a payment the bank
 * took back that had gone through undeposited funds. The amount is above zero
 * for both, and the kind gives the direction. INSERT-ONLY: a deposit is voided
 * whole.
 *
 * @property int $id
 * @property string $kind
 * @property int $account_id
 * @property string $deposit_date
 * @property int $amount_minor
 * @property string|null $memo
 * @property int|null $returned_payment_id
 * @property int $entry_id
 * @property string $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'deposits', timestamps: false)]
class Deposit extends Model
{
    use InsertOnly;

    /** What a void calls a deposit (its document_type), and its entry's source and kind. */
    public const DOCUMENT_TYPE = 'deposit';

    public const KIND_DEPOSIT = 'deposit';

    public const KIND_RETURN = 'return';

    protected function casts(): array
    {
        return [
            'account_id' => 'integer',
            'amount_minor' => 'integer',
            'returned_payment_id' => 'integer',
            'entry_id' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** "Deposit 3", "Return 4": what it is known by. */
    public function label(): string
    {
        return ($this->kind === self::KIND_RETURN ? 'Return' : 'Deposit')." {$this->id}";
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /** @return BelongsTo<CustomerPayment, $this> */
    public function returnedPayment(): BelongsTo
    {
        return $this->belongsTo(CustomerPayment::class, 'returned_payment_id');
    }

    /** @return BelongsTo<LedgerEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'entry_id');
    }

    /** @return HasMany<DepositLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(DepositLine::class, 'deposit_id')->orderBy('line_no');
    }
}
