<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One settlement record of payables (bill_applications): a bill payment or a
 * vendor credit paying a named bill by an amount on a date (plus applies,
 * minus releases; a release names the application it turns around).
 * INSERT-ONLY. Nothing posts.
 *
 * @property int $id
 * @property int $vendor_bill_id
 * @property string $from_type
 * @property int $from_id
 * @property int $amount_minor
 * @property string $applied_date
 * @property string|null $reason
 * @property int|null $releases_application_id
 * @property string $request_key the key of the form that wrote it, or of the void that released it
 * @property int $line_no its place among the rows that form wrote, from 1; unique with the key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'bill_applications', timestamps: false)]
class BillApplication extends Model
{
    use InsertOnly;

    /** A row of bill_payments. */
    public const FROM_PAYMENT = 'payment';

    /** A row of vendor_credits, of either kind. */
    public const FROM_CREDIT = 'credit';

    protected function casts(): array
    {
        return [
            'vendor_bill_id' => 'integer',
            'from_id' => 'integer',
            'amount_minor' => 'integer',
            'releases_application_id' => 'integer',
            'line_no' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }

    /** @return BelongsTo<VendorBill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(VendorBill::class, 'vendor_bill_id');
    }

    /** The application this one releases. @return BelongsTo<BillApplication, $this> */
    public function released(): BelongsTo
    {
        return $this->belongsTo(self::class, 'releases_application_id');
    }
}
