<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which credit a vendor's refund paid back (vendor_credit_draws): a vendor
 * credit of either kind, or what a bill payment left over, and the amount
 * drawn from it (from_type as BillApplication names them). INSERT-ONLY; a void
 * of the refund gives the draws back from the void's date.
 *
 * @property int $id
 * @property int $refund_id
 * @property string $from_type
 * @property int $from_id
 * @property int $amount_minor
 */
#[Unguarded]
#[Table(name: 'vendor_credit_draws', timestamps: false)]
class VendorCreditDraw extends Model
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

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<VendorCreditRefund, $this> */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(VendorCreditRefund::class, 'refund_id');
    }
}
