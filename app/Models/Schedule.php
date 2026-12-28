<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What comes round (schedules): a kind of document, what to fill in, how
 * often, and from when. It is a setting and posts nothing. App\Recurring\Schedules
 * writes it; its dates are App\Recurring\ScheduleDates', and which of them are
 * still due App\Recurring\DueList's.
 *
 * @property int $id
 * @property string $kind
 * @property string $name
 * @property int|null $contact_id the customer or the vendor; NULL for a journal entry, and for an expense that names none
 * @property int $every how many weeks or months
 * @property string $unit
 * @property string $first_date
 * @property string|null $last_date
 * @property int|null $times how many dates it has in all
 * @property string|null $memo
 * @property int|null $account_id the account an expense is paid from
 * @property string|null $method how an expense is paid
 * @property int $version
 * @property CarbonImmutable|null $retired_at
 * @property string|null $form_key
 * @property int|null $created_by
 */
#[Unguarded]
#[Table(name: 'schedules')]
class Schedule extends Model
{
    public const KIND_INVOICE = 'invoice';

    public const KIND_BILL = 'bill';

    public const KIND_EXPENSE = 'expense';

    public const KIND_JOURNAL = 'journal';

    public const KINDS = [self::KIND_INVOICE, self::KIND_BILL, self::KIND_EXPENSE, self::KIND_JOURNAL];

    public const UNIT_WEEK = 'week';

    public const UNIT_MONTH = 'month';

    public const UNITS = [self::UNIT_WEEK, self::UNIT_MONTH];

    protected function casts(): array
    {
        return [
            'contact_id' => 'integer',
            'every' => 'integer',
            'times' => 'integer',
            'account_id' => 'integer',
            'version' => 'integer',
            'retired_at' => 'immutable_datetime',
            'created_by' => 'integer',
        ];
    }

    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }

    /** @return HasMany<ScheduleLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ScheduleLine::class, 'schedule_id')->orderBy('line_no');
    }

    /** Its answers, in the order recorded. @return HasMany<ScheduleOccurrence, $this> */
    public function occurrences(): HasMany
    {
        return $this->hasMany(ScheduleOccurrence::class, 'schedule_id')->orderBy('id');
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /** The account an expense is paid from. @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
