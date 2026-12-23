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
 * One statement file read into an account, or one line typed by hand
 * (bank_imports): the file's name, size and SHA-256 (the file is not kept), its
 * dates, the bank's balance when it gives one, and what became of each of its
 * lines, as six counts that add up. INSERT-ONLY: a wrong import is taken off
 * whole by a row of bank_import_removals.
 *
 * @property int $id
 * @property int $account_id
 * @property string $format
 * @property string|null $file_name
 * @property int|null $size_bytes
 * @property string|null $sha256
 * @property string $first_date
 * @property string $last_date
 * @property int|null $bank_balance_minor
 * @property string|null $bank_balance_date
 * @property int $file_lines
 * @property int $new_count
 * @property int $already_here_count
 * @property int $looks_alike_count
 * @property int $before_start_count
 * @property int $reconciled_count
 * @property int $left_out_count
 * @property string $request_key
 * @property CarbonImmutable $imported_at
 * @property int|null $imported_by
 */
#[Unguarded]
#[Table(name: 'bank_imports', timestamps: false)]
class BankImport extends Model
{
    use InsertOnly;

    /** What the lines came from. */
    public const FORMATS = ['csv', 'ofx', 'qfx', 'typed'];

    protected function casts(): array
    {
        return [
            'account_id' => 'integer',
            'size_bytes' => 'integer',
            'bank_balance_minor' => 'integer',
            'file_lines' => 'integer',
            'new_count' => 'integer',
            'already_here_count' => 'integer',
            'looks_alike_count' => 'integer',
            'before_start_count' => 'integer',
            'reconciled_count' => 'integer',
            'left_out_count' => 'integer',
            'imported_at' => 'immutable_datetime',
            'imported_by' => 'integer',
        ];
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /** @return HasMany<BankLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BankLine::class, 'bank_import_id')->orderBy('id');
    }

    /** @return HasOne<BankImportRemoval, $this> */
    public function removal(): HasOne
    {
        return $this->hasOne(BankImportRemoval::class, 'bank_import_id');
    }
}
