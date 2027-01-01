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
 * An issued invoice (invoices). INSERT-ONLY: once issued it never changes;
 * a void, an application or a write-off is a row of another table, and its
 * status is worked out from them. kind is "invoice" (with lines, an entry and
 * a stored PDF whose SHA-256 it keeps) or "carried_in" (an open invoice from
 * before the invoicing start date: no lines, no entry, no PDF).
 *
 * @property int $id
 * @property string $kind
 * @property string $number
 * @property int $contact_id
 * @property string $issue_date
 * @property string $due_date
 * @property int|null $terms_days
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
 * @property string|null $note
 * @property string|null $memo
 * @property int|null $entry_id
 * @property string|null $pdf_sha256
 * @property CarbonImmutable $issued_at
 * @property int|null $issued_by
 */
#[Unguarded]
#[Table(name: 'invoices', timestamps: false)]
class Invoice extends Model
{
    use InsertOnly;

    public const KIND_INVOICE = 'invoice';

    public const KIND_CARRIED_IN = 'carried_in';

    protected function casts(): array
    {
        return [
            'contact_id' => 'integer',
            'terms_days' => 'integer',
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

    /** @return HasMany<InvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class, 'invoice_id')->orderBy('line_no');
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
}
