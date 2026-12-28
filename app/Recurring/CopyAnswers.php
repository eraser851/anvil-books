<?php

namespace App\Recurring;

use App\Ledger\Dates;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;

/**
 * "Void and copy" of a document that answers a schedule's date: the copy
 * corrects it, so the copy answers the date, as its next attempt (the recurring
 * documents plan's section N). Without that the date would be due again beside
 * the copy, and be made twice.
 *
 * The answer is written with the copy, in its transaction, by the service that
 * records it: Bills::record() and Expenses::record() when the form names the
 * voided document, and DocumentVoids::voidAndCopy() for an invoice, whose copy
 * is a draft. A bill's or an expense's copy is a form first, recorded when the
 * person says so; until then, or if it never is, the date is due again.
 *
 * An expense that was linked ("This is the one") passes its answer on too, and
 * as the same answer, linked: what corrects the one is the one. A copy may have
 * another amount, date or vendor than the schedule says, as a document made from
 * it may.
 *
 * No answer is written, and the copy is recorded all the same, when the date was
 * answered another way since the void (made again, or skipped), or when the
 * changed schedule no longer has the date. A retired schedule's date is answered
 * as any other: the copy is what became of it.
 *
 * The locks: named() is asked before the transaction, and hold() takes the
 * schedule's row first in it, before the contact, as DueDates does.
 */
final class CopyAnswers
{
    public function __construct(private readonly Answers $answers) {}

    /** The answer that names the voided bill or expense a form is a copy of, if there is one. */
    public function named(string $type, ?int $copiedId): ?ScheduleOccurrence
    {
        return $copiedId === null ? null : $this->answers->namingRow($type, $copiedId);
    }

    /** The answered schedule's row, held; null when there is none. */
    public function hold(?ScheduleOccurrence $named): ?Schedule
    {
        return $named === null ? null : Schedule::query()->whereKey($named->schedule_id)->lockForUpdate()->firstOrFail();
    }

    /** With everything held and the copy written: the copy answers the date, if the date waits for an answer. */
    public function answer(?ScheduleOccurrence $named, ?Schedule $held, int $copyId): ?ScheduleOccurrence
    {
        if ($named === null || $held === null) {
            return null;
        }

        $date = Dates::plain((string) $named->due_date);
        $last = $this->answers->last([$held->id])[$held->id][$date];
        $dates = new ScheduleDates(Dates::plain((string) $held->first_date), $held->every, $held->unit);

        // A date before the first one is of the schedule as it was before a change; its answers are kept.
        if ($last['stands'] || ($date >= $dates->first && ! $dates->has($date))) {
            return null;
        }

        return AnswerRows::write($held, $date, $last['occurrence']->attempt + 1, $named->answer, $named->document_type, $copyId);
    }
}
