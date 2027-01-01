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
 * An issued credit note (credit_notes). INSERT-ONLY. kind is "credit_note"
 * (against one invoice, with lines, an entry and a stored PDF) or
 * "carried_in" (a customer's credit from before the invoicing start date: no
 * invoice, no lines, no entry, no PDF).
 *
 * @property int $id
 * @property string $kind
 * @property string $number
 * @property int $contact_id
 * @property int|null $invoice_id
 * @property string $credit_date
 * @property string $reason
 * @property string $bill_to_name
 * @property string|null $bill_to_address
 * @property string|null $bill_to_email
 * @property string $seller_name
 * @property string|null $seller_address
 * @property string|null $seller_phone
 * @property string|null $seller_email
 * @property string|null $tax_rate_name
 * @property int|null $tax_rate_millionths
 * @property bool $tax_exempt
 * @property string|null $tax_exempt_note
 * @property int $subtotal_minor
 * @property int $taxable_minor
 * @property int $exempt_minor
 * @property int $tax_minor
 * @property int $total_minor
 * @property int|null $entry_id
 * @property string|null $pdf_sha256
 * @property string $request_key
 * @property CarbonImmutable $issued_at
 * @property int|null $issued_by
 */
#[Unguarded]
#[Table(name: 'credit_notes', timestamps: false)]
class CreditNote extends Model
{
    use InsertOnly;

    public const KIND_CREDIT_NOTE = 'credit_note';

    public const KIND_CARRIED_IN = 'carried_in';

    protected function casts(): array
    {
        return [
            'contact_id' => 'integer',
            'invoice_id' => 'integer',
            'tax_rate_millionths' => 'integer',
            'tax_exempt' => 'boolean',
            'subtotal_minor' => 'integer',
            'taxable_minor' => 'integer',
            'exempt_minor' => 'integer',
            'tax_minor' => 'integer',
            'total_minor' => 'integer',
            'entry_id' => 'integer',
            'issued_at' => 'immutable_datetime',
            'issued_by' => 'integer',
        ];
    }

    public function total(): Money
    {
        return Money::ofMinor($this->total_minor);
    }

    /** @return HasMany<CreditNoteLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(CreditNoteLine::class, 'credit_note_id')->orderBy('line_no');
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }
}
