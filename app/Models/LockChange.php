<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * One change of the lock date (lock_changes): a close, a year close or a
 * reopen. INSERT-ONLY: the history of closes and reopens is never rewritten.
 * The lock date is the newest row's closed_through (NULL: nothing closed).
 *
 * @property int $id
 * @property string|null $closed_through
 * @property string $kind
 * @property int|null $fiscal_year
 * @property string|null $reason
 * @property array<string, mixed>|null $checklist
 * @property int|null $changed_by
 * @property CarbonImmutable $changed_at
 */
#[Unguarded]
#[Table(name: 'lock_changes', timestamps: false)]
class LockChange extends Model
{
    use InsertOnly;

    public const CLOSE = 'close';

    public const YEAR_CLOSE = 'year_close';

    public const REOPEN = 'reopen';

    protected function casts(): array
    {
        return [
            'fiscal_year' => 'integer',
            'checklist' => 'array',
            'changed_by' => 'integer',
            'changed_at' => 'immutable_datetime',
        ];
    }
}
