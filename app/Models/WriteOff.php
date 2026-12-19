<?php

namespace App\Models;

use Anvil\Core\Money;
use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A bad debt written off (write_offs): the whole open balance of one invoice,
 * to an expense account. INSERT-ONLY: undoing it is a void of it.
 *
 * @property int $id
 * @property int $invoice_id
 * @property string $write_off_date
 * @property int $amount_minor
 * @property int $account_id
 * @property string $reason
 * @property int $entry_id
 * @property string $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'write_offs', timestamps: false)]
class WriteOff extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'invoice_id' => 'integer',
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
