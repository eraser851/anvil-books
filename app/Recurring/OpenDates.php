<?php

namespace App\Recurring;

use Anvil\Core\Clock;
use App\Models\Schedule;

/**
 * The dates of one schedule that have no answer that stands: those due by
 * today, and those that come after. For the schedule's own page, its change
 * and its retiring. It only reads, for a page to show; DueList is the list of
 * every schedule's.
 */
final class OpenDates
{
    public function __construct(private readonly Answers $answers) {}

    /**
     * The dates due by today; none of a retired schedule.
     *
     * @param  ScheduleDates|null  $dates  as they would be after a change; the schedule's own when null
     * @return list<string>
     */
    public function due(Schedule $schedule, ?ScheduleDates $dates = null): array
    {
        if ($schedule->isRetired()) {
            return [];
        }

        $answers = $this->answers->last([$schedule->id])[$schedule->id] ?? [];

        return array_values(array_filter(
            ($dates ?? ScheduleDates::of($schedule))->through(Clock::date()),
            static fn (string $date): bool => ! ($answers[$date]['stands'] ?? false),
        ));
    }

    /**
     * The next dates after a day, at most so many.
     *
     * @return list<string>
     */
    public static function after(ScheduleDates $dates, string $day, int $most): array
    {
        $next = [];

        while (count($next) < $most && ($day = $dates->after($day)) !== null) {
            $next[] = $day;
        }

        return $next;
    }
}
