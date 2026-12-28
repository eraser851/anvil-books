<?php

namespace App\Recurring;

use Anvil\Core\Clock;
use App\Invoicing\DocumentVoids;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A schedule's date answered (the recurring documents plan's sections L and N).
 * There are three answers, and each is written once:
 *  - make(): "Make it". The schedule's bill or expense is recorded, or its
 *    invoice or journal entry is made as a draft, and the answer names it. Both
 *    are written in one transaction, the document first, so there is never a
 *    document without its answer or an answer without its document.
 *  - link(): "This is the one". An expense recorded already is the answer.
 *    Nothing posts and the expense does not change.
 *  - skip(): nothing is made for this date. It is final.
 *
 * Nothing here posts by itself: the document's own service does, with its own
 * numbers, rules and refusals, all of which are passed on.
 *
 * Which date is open. Refused, with nothing written: a retired schedule, a date
 * that is not one of the schedule's, a date with an answer that stands, a date
 * that has not come, and an attempt that is not the one now open. The attempt is
 * one more than the date's last answer's: a date is done again once its bill,
 * its expense or the invoice issued from its draft is void, or its draft was
 * discarded. So a window opened for the first attempt does nothing after that.
 *
 * Sent twice. What is made carries a key worked from the schedule, the date and
 * the attempt (requestKey()), so two windows make one document and the second
 * gets the first's back, also when that one is void by then or the schedule is
 * retired. A link of the same expense and a skip, sent twice, give the first
 * answer back; the first skip's reason stays.
 *
 * What is made is what the schedule says when it is made, also for a date that
 * was due before the schedule was changed.
 *
 * The locks, in this order and before anything is read in the transaction:
 *  1. the schedule's row. No other kind of writer takes one: only Schedules, and
 *     CopyAnswers, which takes it first too. So nothing that holds a contact or
 *     the ledger ever waits for a schedule;
 *  2. the contact's row (a journal entry's draft: its lines' contacts, by id);
 *  3. for a link, the expense's row, as its void takes it after the contact;
 *  4. for what is made, the ledger's writer lock, last. A link and a skip post
 *     nothing and do not take it.
 *
 * make() asks first, outside its transaction (as App\Banking\BankRecordings
 * does): a refusal then uses up no id on MySQL and MariaDB, and names everything
 * at once. The same is asked again under the locks, and that is what counts. If
 * the schedule was changed between the two, it is refused. Call make() with no
 * transaction open: in a caller's, those first reads would hide what others wrote.
 */
final class DueDates
{
    public const REASON_LIMIT = DocumentVoids::REASON_LIMIT;

    public function __construct(
        private readonly Answers $answers,
        private readonly ScheduleForms $forms,
        private readonly ScheduleDocuments $documents,
        private readonly ScheduleHistory $history,
        private readonly ExpensesThatFit $fit,
    ) {}

    /** The key of what is made for a date at an attempt; a draft's form key is the same one (RequestKeys::asFormKey()). */
    public static function requestKey(int $scheduleId, string $dueDate, int $attempt): string
    {
        return substr(hash('sha256', "schedule|{$scheduleId}|{$dueDate}|{$attempt}"), 0, 32);
    }

    /**
     * What make() would do now, writing and locking nothing, for the page that asks before it:
     *  - form: the document's form, filled in;
     *  - refusals: every one make() would give;
     *  - document: what the bill's or the expense's own preview() says; null for a draft, or when the date is not open.
     *
     * @param  array<string, mixed>  $typed  as make() takes them
     * @return array{form: array<string, mixed>, refusals: list<Refusal>, document: array<string, mixed>|null}
     */
    public function preview(Schedule|int $schedule, string $dueDate, int $attempt, array $typed = []): array
    {
        $schedule = self::read($schedule);

        if (($refusals = $this->notOpen($schedule, $dueDate, $attempt)) !== []) {
            return ['form' => [], 'refusals' => $refusals, 'document' => null];
        }

        $form = $this->documents->form($schedule, $dueDate, $typed);
        $document = $this->documents->preview($schedule, $form);

        return ['form' => $form, 'refusals' => $document['refusals'], 'document' => ScheduleDocuments::isDraft($schedule->kind) ? null : $document];
    }

    /**
     * Make the date's document, or return the one this attempt already made.
     *
     * @param  int  $attempt  the attempt the page was opened for (DueLine::$attempt)
     * @param  array<string, mixed>  $typed  a bill's or an expense's: the fields of Bills::record() or Expenses::record() that were
     *                                       typed over the schedule's or into what it leaves empty (ScheduleDocuments::form()). None for an invoice or a journal entry
     *
     * @throws Refused nothing was written
     */
    public function make(Schedule|int $schedule, string $dueDate, int $attempt, array $typed = []): MadeFromSchedule
    {
        $schedule = self::read($schedule);
        $key = self::requestKey($schedule->id, $dueDate, $attempt);

        if (($made = $this->madeAlready($schedule, $dueDate, $attempt, $key)) !== null) {
            return $made;
        }

        try {
            self::refuse($this->notOpen($schedule, $dueDate, $attempt));
            $form = $this->documents->form($schedule, $dueDate, $typed);
            self::refuse($this->documents->preview($schedule, $form)['refusals']);

            return DB::transaction(function () use ($schedule, $dueDate, $attempt, $form, $key): MadeFromSchedule {
                if (self::locked($schedule)->version !== $schedule->version) {
                    throw Refused::because(Reasons::SCHEDULE_CHANGED_ELSEWHERE, "{$schedule->name} was changed a moment ago. Open what is due again to see what it says now.");
                }

                $document = $this->documents->write($schedule, $form, $key);

                if (! $document->wasRecentlyCreated) {
                    return $this->madeAlready($schedule, $dueDate, $attempt, $key) ?? throw new LogicException("The key of {$schedule->name}, {$dueDate}, attempt {$attempt} was used by a document that is not its answer.");
                }

                // What was asked before the transaction, asked again with everything held. A refusal takes the document back with it.
                self::refuse($this->notOpen($schedule, $dueDate, $attempt));

                return new MadeFromSchedule($document, AnswerRows::write($schedule, $dueDate, $attempt, ScheduleOccurrence::MADE, ScheduleDocuments::typeOf($schedule->kind), $document->id));
            });
        } catch (Refused $refused) {
            // The same form sent at the same moment may have made it since: then that is the answer, not the refusal.
            return $this->madeAlready($schedule, $dueDate, $attempt, $key) ?? throw $refused;
        }
    }

    /**
     * Answer the date with an expense recorded already, or return the answer
     * when this expense is it. It must fit at this moment (ExpensesThatFit).
     *
     * @throws Refused nothing was written
     */
    public function link(Schedule|int $schedule, string $dueDate, int $attempt, Expense|int $expense): ScheduleOccurrence
    {
        $expenseId = $expense instanceof Expense ? $expense->id : $expense;

        return DB::transaction(function () use ($schedule, $dueDate, $attempt, $expenseId): ScheduleOccurrence {
            $schedule = self::locked($schedule);

            if ($schedule->contact_id !== null) {
                Contact::query()->whereKey($schedule->contact_id)->lockForUpdate()->first();
            }

            $expense = Expense::query()->whereKey($expenseId)->lockForUpdate()->first();
            $first = $this->answerOf($schedule, $dueDate, $attempt);

            if ($first?->answer === ScheduleOccurrence::LINKED && $first->document_id === $expenseId) {
                return $first;
            }

            self::refuse($this->notOpen($schedule, $dueDate, $attempt));
            self::refuse($this->fit->refusals($schedule, $this->forms->amount($schedule), $dueDate, $expense));

            return AnswerRows::write($schedule, $dueDate, $attempt, ScheduleOccurrence::LINKED, Expense::DOCUMENT_TYPE, $expenseId);
        });
    }

    /**
     * Skip the date, or return the skip already recorded. It needs no account
     * and no contact, so it is taken also while the schedule is to be repaired.
     *
     * @throws Refused nothing was written
     */
    public function skip(Schedule|int $schedule, string $dueDate, int $attempt, ?string $reason = null): ScheduleOccurrence
    {
        $reason = SettlementForms::text($reason);

        return DB::transaction(function () use ($schedule, $dueDate, $attempt, $reason): ScheduleOccurrence {
            $schedule = self::locked($schedule);
            $first = $this->answerOf($schedule, $dueDate, $attempt);

            if ($first?->answer === ScheduleOccurrence::SKIPPED) {
                return $first;
            }

            self::refuse([
                ...$this->notOpen($schedule, $dueDate, $attempt),
                ...($reason !== null && mb_strlen($reason) > self::REASON_LIMIT ? [Refusal::of(Reasons::TOO_LONG, 'A reason is at most '.self::REASON_LIMIT.' characters.')] : []),
            ]);

            return AnswerRows::write($schedule, $dueDate, $attempt, ScheduleOccurrence::SKIPPED, reason: $reason);
        });
    }

    /**
     * Why the date can't be answered at this attempt: one reason, the first that holds.
     *
     * @return list<Refusal>
     */
    private function notOpen(Schedule $schedule, string $dueDate, int $attempt): array
    {
        if ($schedule->isRetired()) {
            return [Refusal::of(Reasons::SCHEDULE_RETIRED, "{$schedule->name} is retired, so nothing of it is due. Record the document by itself, or make a new schedule.")];
        }

        if (! Dates::isDate($dueDate) || ! ScheduleDates::of($schedule)->has($dueDate)) {
            return [Refusal::of(Reasons::NOT_A_SCHEDULE_DATE, Dates::isDate($dueDate) ? sprintf('%s is not one of the dates of %s. Choose a date from what is due.', Dates::words($dueDate), $schedule->name) : null)];
        }

        $last = $this->answers->last([$schedule->id])[$schedule->id][$dueDate] ?? null;

        return match (true) {
            $last !== null && $last['stands'] => [Refusal::of(Reasons::DATE_ANSWERED, $this->answered($last['occurrence'], $schedule, $dueDate))],
            $dueDate > Clock::date() => [Refusal::of(Reasons::DATE_NOT_DUE_YET, sprintf('%s of %s is not due yet. It can be answered from that day on.', Dates::words($dueDate), $schedule->name))],
            $attempt !== ($last['occurrence']->attempt ?? 0) + 1 => [Refusal::of(Reasons::ATTEMPT_IS_OVER, sprintf('What this page was opened for is over: %s of %s has been answered and is due again. Open what is due again, and start from there.', Dates::words($dueDate), $schedule->name))],
            default => [],
        };
    }

    /** What answered the date, and what to do about it. */
    private function answered(ScheduleOccurrence $row, Schedule $schedule, string $dueDate): string
    {
        $label = $this->history->read(new Collection([$row]))[0]->label;
        $date = sprintf('%s of %s', Dates::words($dueDate), $schedule->name);

        return match (true) {
            $row->answer === ScheduleOccurrence::SKIPPED => "{$date} was skipped, and a skip is final. If it is wanted after all, record the document by itself.",
            $row->answer === ScheduleOccurrence::LINKED => "{$date} is answered already: {$label} is the one. If that is wrong, void {$label}, and the date is due again.",
            str_starts_with((string) $label, 'Invoice draft'), str_starts_with((string) $label, 'Journal draft') => "{$date} is answered already: {$label} was made for it. Change that draft, or discard it, and the date is due again.",
            $schedule->kind === Schedule::KIND_JOURNAL => "{$date} is answered already: {$label} was posted for it. Correct that entry instead.",
            default => "{$date} is answered already: {$label} was made for it. If that is wrong, void {$label}, and the date is due again.",
        };
    }

    /** What this attempt made already, if its document is still there. */
    private function madeAlready(Schedule $schedule, string $dueDate, int $attempt, string $key): ?MadeFromSchedule
    {
        $row = $this->answerOf($schedule, $dueDate, $attempt);
        $document = $row?->answer === ScheduleOccurrence::MADE ? $this->documents->madeWith($row, $key) : null;

        return $row === null || $document === null ? null : new MadeFromSchedule($document, $row);
    }

    private function answerOf(Schedule $schedule, string $dueDate, int $attempt): ?ScheduleOccurrence
    {
        // MySQL answers a comparison with what is not a date with an error.
        return Dates::isDate($dueDate) ? ScheduleOccurrence::query()->where('schedule_id', $schedule->id)->where('due_date', $dueDate)->where('attempt', $attempt)->first() : null;
    }

    /** The schedule as it is now, not as the caller read it. */
    private static function read(Schedule|int $schedule): Schedule
    {
        return Schedule::query()->with(['lines.account', 'contact', 'account'])->findOrFail($schedule instanceof Schedule ? $schedule->id : $schedule);
    }

    private static function locked(Schedule|int $schedule): Schedule
    {
        return Schedule::query()->whereKey($schedule instanceof Schedule ? $schedule->id : $schedule)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  list<Refusal>  $refusals
     *
     * @throws Refused when there is one
     */
    private static function refuse(array $refusals): void
    {
        if ($refusals !== []) {
            throw new Refused($refusals);
        }
    }
}
