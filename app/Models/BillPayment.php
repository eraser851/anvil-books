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
 * Money paid to a vendor for its bills (bill_payments), out of a bank or card
 * account. INSERT-ONLY: one recorded by mistake is voided. Which bills it paid
 * is in bill_applications; what it left over is worked out from them.
 *
 * @property int $id
 * @property int $contact_id the vendor
 * @property string $payment_date
 * @property int $account_id the bank or card account the money left
 * @property int $amount_minor
 * @property string $method one of Expense::METHODS
 * @property string|null $reference
 * @property string|null $memo
 * @property int|null $copied_from_bill_payment_id the voided payment this one corrects
 * @property int $entry_id
 * @property string $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'bill_payments', timestamps: false)]
class BillPayment extends Model
{
    use InsertOnly;

    /** What a void or its entry's source calls a row of this table. */
    public const DOCUMENT_TYPE = 'bill_payment';

    protected function casts(): array
    {
        return [
            'contact_id' => 'integer',
            'account_id' => 'integer',
            'amount_minor' => 'integer',
            'copied_from_bill_payment_id' => 'integer',
            'entry_id' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** "Bill payment 14": what it is known by. */
    public function label(): string
    {
        return "Bill payment {$this->id}";
    }

    /** What it paid and what was released again, in the order recorded. @return HasMany<BillApplication, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(BillApplication::class, 'from_id')->where('from_type', BillApplication::FROM_PAYMENT)->orderBy('id');
    }

    /** What refunds drew from what it left over, those of void refunds included. @return HasMany<VendorCreditDraw, $this> */
    public function draws(): HasMany
    {
        return $this->hasMany(VendorCreditDraw::class, 'from_id')->where('from_type', BillApplication::FROM_PAYMENT)->orderBy('id');
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /** The bank or card account. @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /** @return BelongsTo<LedgerEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'entry_id');
    }

    /** The voided payment this one was copied from. @return BelongsTo<BillPayment, $this> */
    public function copiedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'copied_from_bill_payment_id');
    }
}
