<?php

namespace App\Http\Recurring;

use Anvil\Core\Clock;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Recurring\DueLine;
use App\Recurring\DueList;
use App\Recurring\OpenDates;
use App\Recurring\PastAnswer;
use App\Recurring\ScheduleDates;
use App\Recurring\ScheduleHistory;
use Illuminate\Http\Response;

/**
 * What is due (mockups/books-0.12: due, due-may-be, due-repair, due-closed,
 * recurring-empty), and the same list with why nothing was made, skipped or
 * linked (refused-old-window): a page opened before for a date that is no
 * longer open is answered with what is due now.
 */
final class DuePage
{
    /** The reasons that are about the date or its page, and not about what the schedule fills in. */
    private const OF_THE_DATE = [
        Reasons::SCHEDULE_RETIRED, Reasons::NOT_A_SCHEDULE_DATE, Reasons::DATE_ANSWERED, Reasons::DATE_NOT_DUE_YET, Reasons::ATTEMPT_IS_OVER, Reasons::SCHEDULE_CHANGED_ELSEWHERE,
    ];

    public function __construct(
        private readonly DueList $due,
        private readonly Lock $lock,
        private readonly ScheduleHistory $history,
    ) {}

    /** @param array{title: string, sentences: list<string>}|null $refused */
    public function show(?array $refused = null, int $code = 200): Response
    {
        $today = Clock::date();
        $lines = $this->due->on($today);
        $any = $lines !== [] || Schedule::query()->exists();

        return response()->view($any ? 'recurring.due' : 'recurring.empty', [
            'today' => $today,
            'lines' => $lines,
            // Said once, over the list, when a date is offered another.
            'closedThrough' => array_filter($lines, static fn (DueLine $line): bool => $line->dateMoved()) === [] ? null : $this->lock->closedThrough(),
            'next' => $any && $lines === [] ? self::next($today) : null,
            'refused' => $refused,
            'tab' => 'recurring',
        ], $code);
    }

    /**
     * The list, with what was refused above it. Nothing was written.
     *
     * @param  string  $title  "Nothing was made."
     * @param  list<Refusal>  $refusals
     */
    public function refused(string $title, array $refusals, Schedule $schedule, string $date, int $attempt, int $code = 409): Response
    {
        return $this->show(['title' => $title, 'sentences' => array_values(array_unique(array_map(
            fn (Refusal $refusal): string => $refusal->reason === Reasons::ATTEMPT_IS_OVER ? $this->over($schedule, $date, $attempt) ?? $refusal->sentence : $refusal->sentence,
            $refusals,
        )))], $code);
    }

    /** @param list<Refusal> $refusals */
    public static function isOfTheDate(array $refusals): bool
    {
        return array_intersect(array_column($refusals, 'reason'), self::OF_THE_DATE) !== [];
    }

    /** How many dates wait now, for the tab's words. */
    public static function count(): int
    {
        return count(app(DueList::class)->on(Clock::date()));
    }

    /** What became of the answer the page was opened for, in the words of a person who has the page open; null when there is none. */
    private function over(Schedule $schedule, string $date, int $attempt): ?string
    {
        foreach ($this->history->of($schedule) as $past) {
            foreach ($past->dueDate === $date ? $past->answers : [] as $answer) {
                if ($answer->occurrence->attempt !== $attempt || $answer->stands()) {
                    continue;
                }

                $what = match (true) {
                    $answer->state === PastAnswer::DISCARDED => 'Its draft for '.Dates::words($date).' was discarded',
                    $answer->occurrence->answer === ScheduleOccurrence::LINKED => "{$answer->label}, which answered ".Dates::words($date).', was voided',
                    default => "{$answer->label}, made for ".Dates::words($date).', was voided',
                };

                return "The page you used was open from before. {$what}, so that date is due again. Here is the list as it is now: choose \"Make it\" on it if you still want the ".ScheduleWords::noun($schedule->kind).'.';
            }
        }

        return null;
    }

    /** The first date to come of any schedule in use, with its schedule. @return array{date: string, schedule: Schedule}|null */
    private static function next(string $today): ?array
    {
        $next = null;

        foreach (Schedule::query()->whereNull('retired_at')->orderBy('name')->orderBy('id')->get() as $schedule) {
            $date = OpenDates::after(ScheduleDates::of($schedule), $today, 1)[0] ?? null;

            if ($date !== null && ($next === null || $date < $next['date'])) {
                $next = ['date' => $date, 'schedule' => $schedule];
            }
        }

        return $next;
    }
}
