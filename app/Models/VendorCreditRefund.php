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
 * Money a vendor paid back out of its credit (vendor_credit_refunds), into a
 * bank or card account. INSERT-ONLY: a refund recorded by mistake is voided.
 * What it was drawn from is in vendor_credit_draws, which add up to it. A
 * refund of an expense is an expense of the kind "vendor_refund", not this.
 *
 * @property int $id
 * @property int $contact_id the vendor
 * @property string $refund_date
 * @property int $account_id the bank or card account the money came into
 * @property int $amount_minor
 * @property string $method one of Expense::METHODS
 * @property string|null $reference
 * @property string|null $memo
 * @property int $entry_id
 * @property string $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'vendor_credit_refunds', timestamps: false)]
class VendorCreditRefund extends Model
{
    use InsertOnly;

    /** What a void or its entry's source calls a row of this table. */
    public const DOCUMENT_TYPE = 'vendor_credit_refund';

    protected function casts(): array
    {
        return [
            'contact_id' => 'integer',
            'account_id' => 'integer',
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

    /** "Credit refund 14": what it is known by. */
    public function label(): string
    {
        return "Credit refund {$this->id}";
    }

    /** @return HasMany<VendorCreditDraw, $this> */
    public function draws(): HasMany
    {
        return $this->hasMany(VendorCreditDraw::class, 'refund_id')->orderBy('id');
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
}
