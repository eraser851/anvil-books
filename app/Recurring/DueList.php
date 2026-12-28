<?php

namespace App\Recurring;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Models\Schedule;

/**
 * What is due (the recurring documents plan's section L): on a day, every date
 * of every schedule, up to and including that day, that has no answer that
 * stands. It is worked out each time it is asked for: nothing is stored, nothing
 * runs by itself, and nothing is written. It is for a page to show: a writer holds
 * the schedule's row and asks again.
 *
 * The lines are in the order of their due dates and, on one date, in the order
 * the schedules were made. A schedule's dates count from its first date, also
 * when it was made later. A retired schedule has none.
 *
 * What a line shows is what the schedule says now, also for a date that was due
 * before it was changed. A schedule that names a retired account or contact is
 * still listed, with what to repair.
 *
 * What is still due when a year is closed is this list on the year's last day.
 */
final class DueList
{
    public function __construct(
        private readonly Answers $answers,
        private readonly ScheduleForms $forms,
        private readonly Lock $lock,
        private readonly ExpensesThatFit $fit,
    ) {}

    /** @return list<DueLine> */
    public function on(string $day): array
    {
        Dates::require($day);
        $schedules = Schedule::query()->with(['lines.account', 'contact', 'account'])->whereNull('retired_at')->where('first_date', '<=', $day)->orderBy('id')->get();
        $answers = $this->answers->last($schedules->modelKeys());
        $open = $this->lock->firstOpenDate();
        $lines = [];

        foreach ($schedules as $schedule) {
            $due = array_filter(ScheduleDates::of($schedule)->through($day), static fn (string $date): bool => ! ($answers[$schedule->id][$date]['stands'] ?? false));

            if ($due === []) {
                continue;
            }

            $amount = $this->forms->amount($schedule);
            $toRepair = $this->forms->toRepair($schedule);
            $mayBe = $this->fit->offered($schedule, $amount, array_values($due));

            foreach ($due as $date) {
                $lines[] = new DueLine(
                    $schedule,
                    $date,
                    ($answers[$schedule->id][$date]['occurrence']->attempt ?? 0) + 1,
                    $open === null ? $date : max($date, $open),
                    $amount === null ? null : Money::ofMinor($amount),
                    $toRepair,
                    $mayBe[$date] ?? [],
                );
            }
        }

        usort($lines, static fn (DueLine $a, DueLine $b): int => [$a->dueDate, $a->schedule->id] <=> [$b->dueDate, $b->schedule->id]);

        return $lines;
    }
}
