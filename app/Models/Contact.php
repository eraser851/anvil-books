<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer, a vendor, both or neither (contacts): neither is someone asked
 * for an estimate who has bought nothing yet. A contact named on a ledger line is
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
 * @property int|null $terms_days a customer's payment terms in days (NULL: the install's default; 0: due on receipt)
 * @property bool $tax_exempt
 * @property string|null $tax_exempt_note printed on every estimate and invoice to an exempt contact
 * @property int|null $default_account_id a vendor's default account: the first line of a new expense starts with it
 * @property int|null $vendor_terms_days a vendor's payment terms in days (NULL: none, so its bills are due on their own date)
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
            'terms_days' => 'integer',
            'tax_exempt' => 'boolean',
            'default_account_id' => 'integer',
            'vendor_terms_days' => 'integer',
        ];
    }

    /** @return HasMany<LedgerLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(LedgerLine::class, 'contact_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function defaultAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'default_account_id');
    }
}
