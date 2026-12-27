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
 * A vendor's credit (vendor_credits): what it takes off what is owed to it,
 * for one bill or for none. kind is "vendor_credit" or "carried_in" (a credit
 * from before the payables start date: no lines and no entry). INSERT-ONLY:
 * one recorded by mistake is voided. What is left of it is worked out from
 * what was applied and what was paid back. Its lines add up to its total.
 *
 * @property int $id
 * @property string $kind
 * @property int $contact_id the vendor
 * @property string|null $number the vendor's own number
 * @property string $credit_date
 * @property int|null $vendor_bill_id the bill it is for, when it names one
 * @property int $total_minor
 * @property string|null $memo
 * @property int|null $copied_from_vendor_credit_id the voided credit this one corrects
 * @property int|null $entry_id NULL only when carried in
 * @property string $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'vendor_credits', timestamps: false)]
class VendorCredit extends Model
{
    use InsertOnly;

    public const KIND_VENDOR_CREDIT = 'vendor_credit';

    public const KIND_CARRIED_IN = 'carried_in';

    /** What a void, a file or its entry's source calls a row of this table. */
    public const DOCUMENT_TYPE = 'vendor_credit';

    protected function casts(): array
    {
        return [
            'contact_id' => 'integer',
            'vendor_bill_id' => 'integer',
            'total_minor' => 'integer',
            'copied_from_vendor_credit_id' => 'integer',
            'entry_id' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function total(): Money
    {
        return Money::ofMinor($this->total_minor);
    }

    /** "Vendor credit 14": what it is known by. */
    public function label(): string
    {
        return "Vendor credit {$this->id}";
    }

    public function isCarriedIn(): bool
    {
        return $this->kind === self::KIND_CARRIED_IN;
    }

    /** @return HasMany<VendorCreditLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(VendorCreditLine::class, 'vendor_credit_id')->orderBy('line_no');
    }

    /** What it paid and what was released again, in the order recorded. @return HasMany<BillApplication, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(BillApplication::class, 'from_id')->where('from_type', BillApplication::FROM_CREDIT)->orderBy('id');
    }

    /** What refunds drew from it, those of void refunds included. @return HasMany<VendorCreditDraw, $this> */
    public function draws(): HasMany
    {
        return $this->hasMany(VendorCreditDraw::class, 'from_id')->where('from_type', BillApplication::FROM_CREDIT)->orderBy('id');
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /** The bill it is for. @return BelongsTo<VendorBill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(VendorBill::class, 'vendor_bill_id');
    }

    /** @return BelongsTo<LedgerEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'entry_id');
    }

    /** The voided credit this one was copied from. @return BelongsTo<VendorCredit, $this> */
    public function copiedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'copied_from_vendor_credit_id');
    }
}
