<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bank rule (bank_rules): what to suggest for a bank line with these words. It
 * suggests and never records. A setting: it can be changed, moved and retired,
 * each with a history line, and nothing recorded changes with it. account is
 * the bank account it is for (none: all of them); toAccount is the account the
 * suggested document's line goes to.
 *
 * @property int $id
 * @property int $sort_order
 * @property int|null $account_id
 * @property string $how
 * @property string $text
 * @property string $direction
 * @property int|null $amount_minor
 * @property string $kind
 * @property int|null $contact_id
 * @property int|null $to_account_id
 * @property string|null $memo
 * @property CarbonImmutable|null $retired_at
 */
#[Unguarded]
#[Table(name: 'bank_rules')]
class BankRule extends Model
{
    public const HOW = ['contains', 'starts_with', 'exactly'];

    public const DIRECTIONS = ['in', 'out', 'either'];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'account_id' => 'integer',
            'amount_minor' => 'integer',
            'contact_id' => 'integer',
            'to_account_id' => 'integer',
            'retired_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'to_account_id');
    }

    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }
}
