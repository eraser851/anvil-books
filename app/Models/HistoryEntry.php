<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * One line of the activity history (activity_history), in the same shape as
 * Anvil Keep's. INSERT-ONLY: lines are only ever added.
 *
 * @property int $id
 * @property CarbonImmutable $happened_at
 * @property int|null $user_id
 * @property string $action
 * @property string $subject_type
 * @property int|null $subject_id
 * @property string|null $batch
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed>|null $new_values
 */
#[Unguarded]
#[Table(name: 'activity_history', timestamps: false)]
class HistoryEntry extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'happened_at' => 'immutable_datetime',
            'user_id' => 'integer',
            'subject_id' => 'integer',
            'old_values' => 'array',
            'new_values' => 'array',
        ];
    }
}
