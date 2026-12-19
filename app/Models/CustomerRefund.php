<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * Money paid back to a customer out of its credit (customer_refunds), from a
 * bank-type account. INSERT-ONLY: a refund recorded by mistake is voided.
 *
 * @property int $id
 * @property int $contact_id
 * @property string $refund_date
 * @property int $amount_minor
 * @property int $account_id
 * @property string $method
 * @property string|null $reference
 * @property string|null $memo
 * @property int $entry_id
 * @property string $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'customer_refunds', timestamps: false)]
class CustomerRefund extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'contact_id' => 'integer',
            'amount_minor' => 'integer',
            'account_id' => 'integer',
            'entry_id' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function amount(): Money
    {
        return Money::ofMinor($this->amount_minor);
    }
}
