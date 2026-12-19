<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * One settlement record (applications): a payment, a credit note or a
 * write-off paying a named invoice by an amount on a date (plus applies,
 * minus releases; a release names the application it turns around).
 * INSERT-ONLY. Nothing posts.
 *
 * @property int $id
 * @property int $invoice_id
 * @property string $from_type
 * @property int $from_id
 * @property int $amount_minor
 * @property string $applied_date
 * @property string|null $reason
 * @property int|null $releases_application_id
 * @property string|null $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'applications', timestamps: false)]
class InvoiceApplication extends Model
{
    use InsertOnly;

    public const FROM_PAYMENT = 'payment';

    public const FROM_CREDIT_NOTE = 'credit_note';

    public const FROM_WRITE_OFF = 'write_off';

    protected function casts(): array
    {
        return [
            'invoice_id' => 'integer',
            'from_id' => 'integer',
            'amount_minor' => 'integer',
            'releases_application_id' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }
}
