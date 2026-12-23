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
 * A person's word that these bank lines are those money lines (bank_matches):
 * both sides, in its lines, add up to the same amount on one account. made says
 * whether they were matched, or the document was recorded from the bank's line,
 * or the bank returned the payment. INSERT-ONLY: a match is taken off by a row
 * of bank_match_removals.
 *
 * @property int $id
 * @property int $account_id
 * @property string $made
 * @property int|null $rule_id
 * @property string|null $document_type
 * @property int|null $document_id
 * @property string|null $reason
 * @property string $request_key
 * @property CarbonImmutable $matched_at
 * @property int|null $matched_by
 */
#[Unguarded]
#[Table(name: 'bank_matches', timestamps: false)]
class BankMatch extends Model
{
    use InsertOnly;

    public const MADE = ['matched', 'recorded', 'returned'];

    protected function casts(): array
    {
        return [
            'account_id' => 'integer',
            'rule_id' => 'integer',
            'document_id' => 'integer',
            'matched_at' => 'immutable_datetime',
            'matched_by' => 'integer',
        ];
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /** @return BelongsTo<BankRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(BankRule::class, 'rule_id');
    }

    /** @return HasMany<BankMatchLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BankMatchLine::class, 'bank_match_id')->orderBy('id');
    }

    /** @return HasOne<BankMatchRemoval, $this> */
    public function removal(): HasOne
    {
        return $this->hasOne(BankMatchRemoval::class, 'bank_match_id');
    }
}
