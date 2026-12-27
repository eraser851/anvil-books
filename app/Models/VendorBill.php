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
 * A vendor's bill (vendor_bills). kind is "bill" or "carried_in" (what was
 * owed to the vendor before the payables start date: no lines and no entry).
 * INSERT-ONLY: one recorded by mistake is voided; a payment, a credit, a void
 * or a file is a row of its own, and what is still owed is worked out from
 * them. Its lines add up to its total.
 *
 * @property int $id
 * @property string $kind
 * @property int $contact_id the vendor
 * @property string|null $number the vendor's own number
 * @property string $bill_date
 * @property string $due_date
 * @property int $total_minor
 * @property string|null $memo
 * @property int|null $copied_from_vendor_bill_id the voided bill this one corrects
 * @property int|null $entry_id NULL only when carried in
 * @property string $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'vendor_bills', timestamps: false)]
class VendorBill extends Model
{
    use InsertOnly;

    public const KIND_BILL = 'bill';

    public const KIND_CARRIED_IN = 'carried_in';

    /** What a void, a file or its entry's source calls a row of this table. */
    public const DOCUMENT_TYPE = 'vendor_bill';

    protected function casts(): array
    {
        return [
            'contact_id' => 'integer',
            'total_minor' => 'integer',
            'copied_from_vendor_bill_id' => 'integer',
            'entry_id' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function total(): Money
    {
        return Money::ofMinor($this->total_minor);
    }

    /** "Bill 14": what it is known by. The vendor's own number is not unique. */
    public function label(): string
    {
        return "Bill {$this->id}";
    }

    public function isCarriedIn(): bool
    {
        return $this->kind === self::KIND_CARRIED_IN;
    }

    /** @return HasMany<VendorBillLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(VendorBillLine::class, 'vendor_bill_id')->orderBy('line_no');
    }

    /** What paid it and what was released again, in the order recorded. @return HasMany<BillApplication, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(BillApplication::class, 'vendor_bill_id')->orderBy('id');
    }

    /** The vendor credits that name this bill, void ones included. @return HasMany<VendorCredit, $this> */
    public function credits(): HasMany
    {
        return $this->hasMany(VendorCredit::class, 'vendor_bill_id')->orderBy('id');
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /** @return BelongsTo<LedgerEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'entry_id');
    }

    /** The voided bill this one was copied from. @return BelongsTo<VendorBill, $this> */
    public function copiedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'copied_from_vendor_bill_id');
    }
}
