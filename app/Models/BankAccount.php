<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What Books remembers about a bank or card account for reading its files
 * (bank_accounts): the digest that tells its files from another account's and
 * the last four characters (never the number), the answers given about its CSV
 * columns, and how its files write a purchase. A setting: it changes as the
 * person answers, each change with a history line. Nothing writes it until
 * files are imported.
 *
 * @property int $id
 * @property int $account_id
 * @property string|null $file_key
 * @property string|null $last_four
 * @property array<string, mixed>|null $csv_answers
 * @property string|null $sign_answer
 */
#[Unguarded]
#[Table(name: 'bank_accounts')]
class BankAccount extends Model
{
    protected function casts(): array
    {
        return [
            'account_id' => 'integer',
            'csv_answers' => 'array',
        ];
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
