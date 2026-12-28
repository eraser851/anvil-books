<?php

namespace App\Recurring;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Expenses recorded already that may be what a schedule's date waits for (the
 * recurring documents plan's section L: charges the bank shows first). The card
 * is charged, the bank's line is recorded as an expense, and the schedule would
 * make it a second time.
 *
 * Asked for a schedule of a bill or an expense that names a contact and says an
 * amount. An expense fits a date when it has that contact and that amount, is
 * dated at most 7 days before or after it, is not void, and answers no
 * schedule's date yet. A refund and a tax payment are not expenses here.
 *
 * It only reads. A link (DueDates::link()) asks again under its locks.
 */
final class ExpensesThatFit
{
    /** How many days before or after its date an expense may be, the last one included. */
    public const DAYS = 7;

    /** Whether the schedule is one whose date an expense can answer. */
    public static function canBeLinked(Schedule $schedule, ?int $amount): bool
    {
        return in_array($schedule->kind, [Schedule::KIND_BILL, Schedule::KIND_EXPENSE], true) && $schedule->contact_id !== null && $amount !== null;
    }

    /**
     * What fits each of these dates of the schedule, in the order of the expenses' dates and then their ids.
     *
     * @param  int|null  $amount  what the schedule fills in, or null when that is left empty
     * @param  list<string>  $dates
     * @return array<string, list<Expense>> by date; a date with none is left out
     */
    public function offered(Schedule $schedule, ?int $amount, array $dates): array
    {
        if ($dates === [] || ! self::canBeLinked($schedule, $amount)) {
            return [];
        }

        $expenses = Expense::query()
            ->where('kind', Expense::KIND_EXPENSE)
            ->where('contact_id', $schedule->contact_id)
            ->where('amount_minor', $amount)
            ->whereBetween('expense_date', [Dates::addDays(min($dates), -self::DAYS), Dates::addDays(max($dates), self::DAYS)])
            ->whereNotExists(static fn (QueryBuilder $query) => $query->from('voids')->where('document_type', Expense::DOCUMENT_TYPE)->whereColumn('document_id', 'expenses.id'))
            ->whereNotExists(static fn (QueryBuilder $query) => $query->from('schedule_occurrences')->where('document_type', Expense::DOCUMENT_TYPE)->whereColumn('document_id', 'expenses.id'))
            ->orderBy('expense_date')
            ->orderBy('id')
            ->get();
        $offered = [];

        foreach ($dates as $date) {
            foreach ($expenses as $expense) {
                if (self::isNear($expense, $date)) {
                    $offered[$date][] = $expense;
                }
            }
        }

        return $offered;
    }

    /**
     * Why this expense is not the one for this date. The same rules as offered(), said.
     *
     * @return list<Refusal>
     */
    public function refusals(Schedule $schedule, ?int $amount, string $date, ?Expense $expense): array
    {
        if (! self::canBeLinked($schedule, $amount)) {
            return [Refusal::of(Reasons::LINK_NOT_OFFERED, match (true) {
                ! in_array($schedule->kind, [Schedule::KIND_BILL, Schedule::KIND_EXPENSE], true) => null,
                $schedule->contact_id === null => "{$schedule->name} names no contact, so an expense recorded already can't be told to be this one. Make the expense, or skip the date.",
                default => "{$schedule->name} leaves its amount empty, so an expense recorded already can't be told to be this one. Make its document, or skip the date.",
            })];
        }

        if ($expense === null || $expense->kind !== Expense::KIND_EXPENSE) {
            return [Refusal::of(Reasons::LINK_DOES_NOT_FIT, 'Choose an expense that is recorded.')];
        }

        if (DocumentVoid::query()->where('document_type', Expense::DOCUMENT_TYPE)->where('document_id', $expense->id)->exists()) {
            return [Refusal::of(Reasons::LINK_DOES_NOT_FIT, "{$expense->label()} is void, so it can't be the one.")];
        }

        $refusals = [];

        if ($expense->contact_id !== $schedule->contact_id) {
            $refusals[] = Refusal::of(Reasons::LINK_DOES_NOT_FIT, "{$expense->label()} is not of {$schedule->contact?->name}, so it is not the one.");
        }

        if ($expense->amount_minor !== $amount) {
            $refusals[] = Refusal::of(Reasons::LINK_DOES_NOT_FIT, sprintf('%s is %s and the schedule says %s, so it is not the one.', $expense->label(), $expense->amount()->format(), Money::ofMinor((int) $amount)->format()));
        }

        if (! self::isNear($expense, $date)) {
            $refusals[] = Refusal::of(Reasons::LINK_DOES_NOT_FIT, sprintf('%s is dated %s, more than %d days from %s, so it is not the one.', $expense->label(), Dates::words(Dates::plain((string) $expense->expense_date)), self::DAYS, Dates::words($date)));
        }

        if (($named = self::answering($expense)->with('schedule')->first()) !== null) {
            $refusals[] = Refusal::of(Reasons::LINK_EXPENSE_NAMED, sprintf('%s answers %s of %s already, and an expense answers one date.', $expense->label(), Dates::words(Dates::plain((string) $named->due_date)), $named->schedule?->name));
        }

        return $refusals;
    }

    /** The answer that names the expense. While the expense is not void its answer stands, so there is at most one that counts. @return Builder<ScheduleOccurrence> */
    private static function answering(Expense $expense): Builder
    {
        return ScheduleOccurrence::query()->where('document_type', Expense::DOCUMENT_TYPE)->where('document_id', $expense->id);
    }

    private static function isNear(Expense $expense, string $date): bool
    {
        $dated = Dates::plain((string) $expense->expense_date);

        return $dated >= Dates::addDays($date, -self::DAYS) && $dated <= Dates::addDays($date, self::DAYS);
    }
}
