<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An import taken off whole (bank_import_removals), with its reason.
 * INSERT-ONLY, one per import; its rows and its lines stay and stop counting.
 *
 * @property int $id
 * @property int $bank_import_id
 * @property string $reason
 * @property CarbonImmutable $removed_at
 * @property int|null $removed_by
 */
#[Unguarded]
#[Table(name: 'bank_import_removals', timestamps: false)]
class BankImportRemoval extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'bank_import_id' => 'integer',
            'removed_at' => 'immutable_datetime',
            'removed_by' => 'integer',
        ];
    }

    /** @return BelongsTo<BankImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(BankImport::class, 'bank_import_id');
    }
}
