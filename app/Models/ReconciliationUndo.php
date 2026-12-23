<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A finished statement undone (reconciliation_undos), with its reason.
 * INSERT-ONLY, one per statement; its matches stay and are only unlocked.
 *
 * @property int $id
 * @property int $reconciliation_id
 * @property string $reason
 * @property CarbonImmutable $undone_at
 * @property int|null $undone_by
 */
#[Unguarded]
#[Table(name: 'reconciliation_undos', timestamps: false)]
class ReconciliationUndo extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'reconciliation_id' => 'integer',
            'undone_at' => 'immutable_datetime',
            'undone_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Reconciliation, $this> */
    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(Reconciliation::class, 'reconciliation_id');
    }
}
