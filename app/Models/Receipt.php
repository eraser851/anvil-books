<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A PDF or picture kept with an expense, a transfer, a vendor bill or a vendor
 * credit (receipts). The file is in the "receipts" store
 * (App\Expenses\ReceiptStore) under its sha256.
 * INSERT-ONLY: removing a receipt is a row of receipt_removals, and the file
 * stays. document_type "expense" covers all three kinds of the expenses table.
 *
 * @property int $id
 * @property string $document_type
 * @property int $document_id
 * @property string $sha256
 * @property string $name
 * @property string $media_type
 * @property int $size_bytes
 * @property string $request_key
 * @property CarbonImmutable $attached_at
 * @property int|null $attached_by
 */
#[Unguarded]
#[Table(name: 'receipts', timestamps: false)]
class Receipt extends Model
{
    use InsertOnly;

    /** The documents a receipt is kept with, by document_type. */
    public const DOCUMENT_TYPES = ['expense', 'transfer', 'vendor_bill', 'vendor_credit'];

    protected function casts(): array
    {
        return [
            'document_id' => 'integer',
            'size_bytes' => 'integer',
            'attached_at' => 'immutable_datetime',
            'attached_by' => 'integer',
        ];
    }

    /** Its removal, if it was removed. @return HasOne<ReceiptRemoval, $this> */
    public function removal(): HasOne
    {
        return $this->hasOne(ReceiptRemoval::class, 'receipt_id');
    }
}
