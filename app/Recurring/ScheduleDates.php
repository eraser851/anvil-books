<?php

namespace App\Recurring;

use App\Ledger\Dates;
use App\Models\Schedule;
use InvalidArgumentException;

/**
 * The dates of a schedule (the recurring documents plan's section L, the date
 * rule): the first date, and then every so many weeks or months, until a last
 * date or for a number of times, or without end.
 *
 * Each date is worked from the first one, never from the one before it. By
 * months it has the first date's day, or its month's last day when the month is
 * shorter: after January 31 comes February 28 or 29, and then March 31. By weeks
 * it is seven days for each week.
 *
 * A number of times counts dates, however each was answered. A last date is a
 * date of the schedule only when the rule falls on it.
 *
 * Nothing here is stored and nothing is read from the database.
 */
final readonly class ScheduleDates
{
    public function __construct(
        public string $first,
        public int $every,
        public string $unit,
        public ?string $last = null,
        public ?int $times = null,
    ) {
        Dates::require($first);

        if ($every < 1 || ! in_array($unit, Schedule::UNITS, true) || ($times !== null && $times < 1)) {
            throw new InvalidArgumentException('A schedule comes every so many weeks or months, at least one, at least once.');
        }
    }

    public static function of(Schedule $schedule): self
    {
        return new self(
            Dates::plain((string) $schedule->first_date),
            $schedule->every,
            $schedule->unit,
            $schedule->last_date === null ? null : Dates::plain((string) $schedule->last_date),
            $schedule->times,
        );
    }

    /** @return list<string> every date up to and including the day, in order */
    public function through(string $day): array
    {
        $until = $this->last === null ? Dates::require($day) : min(Dates::require($day), $this->last);
        $dates = [];

        for ($index = 0; $this->times === null || $index < $this->times; $index++) {
            $date = $this->at($index);

            if ($date > $until) {
                break;
            }

            $dates[] = $date;
        }

        return $dates;
    }

    /** Whether the date is one of the schedule's. */
    public function has(string $date): bool
    {
        return in_array(Dates::require($date), $this->through($date), true);
    }

    /** The first date after the day, or null when there is none left. */
    public function after(string $day): ?string
    {
        $index = count($this->through($day));
        $date = $this->times !== null && $index >= $this->times ? null : $this->at($index);

        return $date === null || $date <= $day || ($this->last !== null && $date > $this->last) ? null : $date;
    }

    /** The date so many steps after the first, whatever the end. */
    private function at(int $index): string
    {
        $first = Dates::parse($this->first);

        return ($this->unit === Schedule::UNIT_WEEK
            ? $first->addDays(7 * $this->every * $index)
            : $first->addMonthsNoOverflow($this->every * $index))->format('Y-m-d');
    }
}
