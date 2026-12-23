<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * The bank start of an account (bank_starts): a date, the bank's balance on
 * it, the books' balance on it, and the last entry there was when it was
 * given. It posts nothing. INSERT-ONLY: a start is taken off by a row of
 * bank_start_removals, and an account has one standing start at most. Both
 * balances carry the ledger's sign, so what a card is owed is a minus. Given
 * and taken off by App\Banking\BankStarts; what it settles and what it leaves
 * outstanding is read by App\Banking\BankStartReading.
 *
 * @property int $id
 * @property int $account_id
 * @property string $start_date
 * @property int $bank_minor
 * @property int $book_minor
 * @property int $last_entry_id
 * @property string $request_key
 * @property CarbonImmutable $started_at
 * @property int|null $started_by
 */
#[Unguarded]
#[Table(name: 'bank_starts', timestamps: false)]
class BankStart extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'account_id' => 'integer',
            'bank_minor' => 'integer',
            'book_minor' => 'integer',
            'last_entry_id' => 'integer',
            'started_at' => 'immutable_datetime',
            'started_by' => 'integer',
        ];
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /** What the bank had not shown yet on the date. @return HasMany<BankStartItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(BankStartItem::class, 'bank_start_id')->orderBy('id');
    }

    /** @return HasOne<BankStartRemoval, $this> */
    public function removal(): HasOne
    {
        return $this->hasOne(BankStartRemoval::class, 'bank_start_id');
    }
}
