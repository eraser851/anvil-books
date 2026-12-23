<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A finished statement (reconciliations): the end date and the closing balance
 * agreed with the bank, and why the books differed from it then: the books'
 * balance less what was outstanding, plus what straddled the end date.
 * INSERT-ONLY: the latest of an account is undone by a row of
 * reconciliation_undos. The figures carry the ledger's sign.
 *
 * @property int $id
 * @property int $account_id
 * @property string $end_date
 * @property int $closing_minor
 * @property int $book_minor
 * @property int $outstanding_minor
 * @property int $straddling_minor
 * @property int $bank_line_count
 * @property int $outstanding_count
 * @property int $straddling_count
 * @property int $last_entry_id
 * @property int $last_match_id
 * @property string $request_key
 * @property CarbonImmutable $finished_at
 * @property int|null $finished_by
 */
#[Unguarded]
#[Table(name: 'reconciliations', timestamps: false)]
class Reconciliation extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'account_id' => 'integer',
            'closing_minor' => 'integer',
            'book_minor' => 'integer',
            'outstanding_minor' => 'integer',
            'straddling_minor' => 'integer',
            'bank_line_count' => 'integer',
            'outstanding_count' => 'integer',
            'straddling_count' => 'integer',
            'last_entry_id' => 'integer',
            'last_match_id' => 'integer',
            'finished_at' => 'immutable_datetime',
            'finished_by' => 'integer',
        ];
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /** @return HasOne<ReconciliationUndo, $this> */
    public function undo(): HasOne
    {
        return $this->hasOne(ReconciliationUndo::class, 'reconciliation_id');
    }
}
