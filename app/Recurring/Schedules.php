<?php

namespace App\Recurring;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Schedule;
use App\Models\ScheduleLine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Schedules made, changed and retired (the recurring documents plan's sections
 * L and N). A schedule reminds and fills in: nothing here posts, issues, pays
 * or drafts anything. The fields a form gives are App\Recurring\ScheduleForms';
 * "Repeat this" on a document gives the same ones, filled from it.
 *
 * A change names the version its page was opened at, replaces every field but
 * the kind, and makes the next version; with nothing changed, nothing is
 * written. It reaches every date not answered yet, also one already due, and no
 * answer. When the first date or how often changes, each date answered already
 * must still be one of the schedule's or come before its new first date. So rent
 * of the 1st, answered for March and moved to the 5th from January on, is
 * refused: March 5 would be due beside the answered March 1. A first date after
 * the last date answered is always taken; a number of times counts from it.
 *
 * Retiring is a change like any other and makes the next version. A retired
 * schedule has no due dates, keeps its answers and does not change; retired
 * again, it is left as it is.
 *
 * Each write is one transaction and one history line, and joins the caller's
 * transaction when one is open. The lock order: the schedule's row first, before
 * anything else is read, then whatever its rows name.
 */
final class Schedules
{
    public function __construct(
        private readonly ScheduleForms $forms,
        private readonly Answers $answers,
    ) {}

    /**
     * Make a schedule; with a form key, or return the one that form already made.
     *
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function create(string $kind, array $fields, ?string $formKey = null): Schedule
    {
        if (! in_array($kind, Schedule::KINDS, true)) {
            throw new InvalidArgumentException("\"{$kind}\" is not a kind of schedule.");
        }

        if ($formKey !== null && ($existing = $this->byFormKey($formKey)) !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($kind, $fields, $formKey): Schedule {
                [$values, $lines] = $this->forms->read($kind, $fields);
                $schedule = Schedule::query()->create(['kind' => $kind] + $values + [
                    'version' => 1,
                    'retired_at' => null,
                    'form_key' => $formKey,
                    'created_by' => auth()->id(),
                ]);

                $this->writeLines($schedule, $lines);
                History::record(Action::SCHEDULE_CREATED, Action::SUBJECT_SCHEDULE, $schedule->id, null, self::describe($schedule));

                return $schedule;
            });
        } catch (UniqueConstraintViolationException $collision) {
            // The same form at the same moment: the other request's schedule is the answer. Nothing of this one was written.
            return ($formKey !== null ? $this->byFormKey($formKey) : null) ?? throw $collision;
        }
    }

    /** The schedule a form made, if any (a locking read, as JournalDrafts::byFormKey()). */
    public function byFormKey(string $formKey): ?Schedule
    {
        return Schedule::query()->where('form_key', $formKey)->sharedLock()->first();
    }

    /**
     * Change a schedule: every field but its kind is replaced.
     *
     * @param  int  $version  the version the page was opened at
     * @param  array<string, mixed>  $fields
     *
     * @throws Refused nothing was written
     */
    public function change(Schedule|int $schedule, int $version, array $fields): Schedule
    {
        return DB::transaction(function () use ($schedule, $version, $fields): Schedule {
            $schedule = $this->locked($schedule);

            if ($schedule->isRetired()) {
                throw Refused::because(Reasons::SCHEDULE_RETIRED, "{$schedule->name} is retired, so it does not change. Make a new schedule instead.");
            }

            self::refuseAnOldPage($schedule, $version);
            [$values, $lines] = $this->forms->read($schedule->kind, $fields, $schedule);

            if ($values === ScheduleForms::valuesOf($schedule) && $lines === ScheduleForms::linesOf($schedule)) {
                return $schedule;
            }

            $before = self::describe($schedule);
            $schedule->fill($values);
            $this->refuseToLeaveAnAnswerOut($schedule);
            $schedule->version = $version + 1;
            $schedule->save();

            ScheduleLine::query()->where('schedule_id', $schedule->id)->delete();
            $this->writeLines($schedule, $lines);
            History::record(Action::SCHEDULE_CHANGED, Action::SUBJECT_SCHEDULE, $schedule->id, $before, self::describe($schedule));

            return $schedule;
        });
    }

    /**
     * Retire a schedule: nothing of it is due any more.
     *
     * @param  int  $version  the version the page was opened at
     *
     * @throws Refused nothing was written
     */
    public function retire(Schedule|int $schedule, int $version): Schedule
    {
        return DB::transaction(function () use ($schedule, $version): Schedule {
            $schedule = $this->locked($schedule);

            if ($schedule->isRetired()) {
                return $schedule;
            }

            self::refuseAnOldPage($schedule, $version);
            $schedule->forceFill(['retired_at' => Clock::utc(), 'version' => $version + 1])->save();
            History::record(Action::SCHEDULE_RETIRED, Action::SUBJECT_SCHEDULE, $schedule->id, ['retired_at' => null, 'version' => $version], [
                'retired_at' => $schedule->retired_at?->format('Y-m-d H:i:s'),
                'version' => $schedule->version,
            ]);

            return $schedule;
        });
    }

    /** @return array<string, mixed> what a schedule is, for the history */
    public static function describe(Schedule $schedule): array
    {
        return ['kind' => $schedule->kind] + ScheduleForms::valuesOf($schedule) + ['version' => $schedule->version, 'lines' => ScheduleForms::linesOf($schedule)];
    }

    /** @throws Refused */
    private static function refuseAnOldPage(Schedule $schedule, int $version): void
    {
        if ($schedule->version !== $version) {
            throw Refused::because(Reasons::SCHEDULE_CHANGED_ELSEWHERE);
        }
    }

    /**
     * Every date with an answer that stands is before the changed schedule's first date, or is still one of its dates.
     * Its end is not asked about: a schedule may be ended before a date that was answered.
     *
     * @throws Refused
     */
    private function refuseToLeaveAnAnswerOut(Schedule $schedule): void
    {
        if (! $schedule->isDirty(['first_date', 'every', 'unit'])) {
            return;
        }

        $dates = new ScheduleDates((string) $schedule->first_date, $schedule->every, $schedule->unit);
        $answered = array_keys(array_filter($this->answers->last([$schedule->id])[$schedule->id] ?? [], static fn (array $answer): bool => $answer['stands']));

        foreach ($answered as $date) {
            if ($date >= $dates->first && ! $dates->has($date)) {
                throw Refused::because(Reasons::ANSWERED_DATE_LEFT_OUT, sprintf(
                    '%s is answered already and would no longer be a date of this schedule, so the same time could be answered twice. Give a first date after %s.',
                    Dates::words($date),
                    Dates::words(max($answered)),
                ));
            }
        }
    }

    private function locked(Schedule|int $schedule): Schedule
    {
        return Schedule::query()->whereKey($schedule instanceof Schedule ? $schedule->id : $schedule)->lockForUpdate()->firstOrFail();
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function writeLines(Schedule $schedule, array $lines): void
    {
        foreach ($lines as $index => $line) {
            ScheduleLine::query()->create(['schedule_id' => $schedule->id, 'line_no' => $index + 1] + $line);
        }

        $schedule->unsetRelation('lines');
    }
}
