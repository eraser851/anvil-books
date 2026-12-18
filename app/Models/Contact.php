<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer, a vendor or both (contacts). A contact named on a ledger line is
 * never deleted (the lines' foreign key refuses it); it is retired.
 *
 * @property int $id
 * @property string $name
 * @property bool $is_customer
 * @property bool $is_vendor
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $address
 * @property string|null $note
 * @property CarbonImmutable|null $retired_at
 */
#[Unguarded]
#[Table(name: 'contacts')]
class Contact extends Model
{
    protected function casts(): array
    {
        return [
            'is_customer' => 'boolean',
            'is_vendor' => 'boolean',
            'retired_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<LedgerLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(LedgerLine::class, 'contact_id');
    }
}
