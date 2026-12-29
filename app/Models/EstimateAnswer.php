<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One answer to an estimate (estimate_answers): the customer accepted or
 * declined it, or the offer was withdrawn. INSERT-ONLY: a later answer is a new
 * row, and the one recorded last counts. What an estimate reads for it is
 * App\Estimates\EstimateReader's to say.
 *
 * @property int $id
 * @property int $estimate_id
 * @property string $answer
 * @property string $answer_date the day it came, as typed
 * @property string|null $note
 * @property string $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'estimate_answers', timestamps: false)]
class EstimateAnswer extends Model
{
    use InsertOnly;

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    public const ANSWERS = [self::ACCEPTED, self::DECLINED, self::WITHDRAWN];

    protected function casts(): array
    {
        return [
            'estimate_id' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    /** @return BelongsTo<Estimate, $this> */
    public function estimate(): BelongsTo
    {
        return $this->belongsTo(Estimate::class, 'estimate_id');
    }
}
