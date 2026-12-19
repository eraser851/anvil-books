<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * Which credit a refund paid back (refund_draws): a payment, or a credit note
 * of either kind, and the amount drawn from it, oldest first. INSERT-ONLY; a
 * void of the refund gives the draws back from the void's date.
 *
 * @property int $id
 * @property int $refund_id
 * @property string $from_type
 * @property int $from_id
 * @property int $amount_minor
 */
#[Unguarded]
#[Table(name: 'refund_draws', timestamps: false)]
class RefundDraw extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'refund_id' => 'integer',
            'from_id' => 'integer',
            'amount_minor' => 'integer',
        ];
    }
}
