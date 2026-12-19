<?php

namespace App\Models;

use App\Models\Concerns\InsertOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * One "Apply credit" form (credit_applications): the customer, the date and
 * the form's request key, under a unique key, so the same form sent twice
 * applies the credit once. What it applied is in applications, one row per
 * credit drawn from and invoice, carrying the same request key. INSERT-ONLY;
 * nothing posts.
 *
 * @property int $id
 * @property int $contact_id
 * @property string $applied_date
 * @property string $request_key
 * @property CarbonImmutable $recorded_at
 * @property int|null $recorded_by
 */
#[Unguarded]
#[Table(name: 'credit_applications', timestamps: false)]
class CreditApplication extends Model
{
    use InsertOnly;

    protected function casts(): array
    {
        return [
            'contact_id' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }
}
