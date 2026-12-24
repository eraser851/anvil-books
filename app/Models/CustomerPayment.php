<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * Money received from a customer (customer_payments), into a bank-type
 * account, or into undeposited funds until it is paid in with others
 * (App\Banking\Deposits). INSERT-ONLY: a payment recorded by mistake is voided. What it paid
 * is in applications; what it did not is the customer's credit.
 *
 * @property int $id
 * @property int $contact_id
 * @property string $payment_date
 * @property int $amount_minor
 * @property string $method
 * @property string|null $reference
 * @property int $account_id
 * @property string|null $memo
 * @property int $entry_id
 * @property string $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'customer_payments', timestamps: false)]
class CustomerPayment extends Model
{
    use InsertOnly;

    /** The methods a payment or a refund is labelled with: labels only, nothing is processed. */
    public const METHODS = ['check', 'cash', 'card', 'bank_transfer', 'other'];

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
