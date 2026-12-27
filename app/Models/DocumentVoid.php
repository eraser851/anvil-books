<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The void of an issued document (voids): an invoice, a credit note, a
 * payment, a refund or a write-off (App\Invoicing\DocumentVoids), an expense, a
 * vendor refund or a sales tax payment (all three "expense"), a transfer
 * (App\Expenses\ExpenseVoids), a deposit (App\Banking\Deposits), or a vendor
 * bill, a vendor credit, a bill payment or a vendor credit refund, cancelled by
 * the reversal of its entry.
 * INSERT-ONLY. One per document, one per reversal entry.
 *
 * @property int $id
 * @property string $document_type
 * @property int $document_id
 * @property string $void_date
 * @property string $reason
 * @property int $reversal_entry_id
 * @property string $request_key
 * @property CarbonImmutable $voided_at
 * @property int|null $voided_by
 */
#[Unguarded]
#[Table(name: 'voids', timestamps: false)]
class DocumentVoid extends Model
{
    use InsertOnly;

    /** The documents a void names, by document_type. */
    public const DOCUMENT_TYPES = ['invoice', 'credit_note', 'customer_payment', 'customer_refund', 'write_off', 'expense', 'transfer', 'deposit', 'vendor_bill', 'vendor_credit', 'bill_payment', 'vendor_credit_refund'];

    protected function casts(): array
    {
        return [
            'document_id' => 'integer',
            'reversal_entry_id' => 'integer',
            'voided_at' => 'immutable_datetime',
            'voided_by' => 'integer',
        ];
    }

    /** @return BelongsTo<LedgerEntry, $this> */
    public function reversal(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'reversal_entry_id');
    }
}
