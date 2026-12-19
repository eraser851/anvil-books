<?php

namespace App\Ledger;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Models\LedgerEntry;
use App\Models\LockChange;
use Illuminate\Support\Facades\DB;

/**
 * The lock date, "closed through" (the framework plan's section F, F9):
 * nothing dated on or before it posts, and no reversal is dated on or before
 * it. The owner closes the books through the end of a month, and lowers the
 * date again (a reopen) only with a reason. Every change is a new row of
 * lock_changes, never an edit, and one line of the history; the lock date is
 * the newest row's.
 *
 * The year close, with its checklist, is YearClose; it writes its row here.
 *
 * Every change joins the caller's database transaction when one is open and
 * never commits on its own; it holds the ledger's writer lock (see
 * Numbering::holdLedger()), so a close and a posting never cross.
 */
final class Lock
{
    public function __construct(
        private readonly Numbering $numbering,
        private readonly FiscalYear $fiscalYear,
    ) {}

    /** The date the books are closed through, or null when nothing is closed. */
    public function closedThrough(): ?string
    {
        $row = LockChange::query()->orderByDesc('id')->sharedLock()->first(['closed_through']);

        return $row?->closed_through === null ? null : Dates::plain((string) $row->closed_through);
    }

    /** Whether an entry may be dated on this date: after the lock date (the start date is Posting's own rule). */
    public function isOpen(string $date): bool
    {
        $through = $this->closedThrough();

        return $through === null || Dates::require($date) > $through;
    }

    /**
     * The first date an entry may carry: the day after the lock date, or, when
     * nothing is closed, the books' start date (null when there is no opening
     * entry either: then any date is open).
     */
    public function firstOpenDate(): ?string
    {
        $through = $this->closedThrough();

        if ($through !== null) {
            $after = Dates::addDays($through, 1);
            $start = $this->booksStart();

            return $start !== null && $start > $after ? $start : $after;
        }

        return $this->booksStart();
    }

    /**
     * The books' start date: the date of the opening entry (the newest one
     * that is not reversed; section G lets it be reversed and entered again),
     * or null when there is none.
     */
    public function booksStart(): ?string
    {
        $date = LedgerEntry::query()
            ->where('kind', 'opening')
            ->whereNotExists(static function ($query): void {
                $query->from('ledger_entries as reversal')->whereColumn('reversal.reverses_entry_id', 'ledger_entries.id');
            })
            ->orderByDesc('id')
            ->value('entry_date');

        return $date === null ? null : Dates::plain((string) $date);
    }

    /**
     * Close the books through the last day of a month. Refused: a date that is
     * not a month end, a date that does not move the lock later, a date after
     * today, the last day of a fiscal year (that is a year close), and a date
     * after the last day of a fiscal year that is not closed (the year close
     * comes first).
     *
     * @throws Refused
     */
    public function close(string $through): LockChange
    {
        Dates::require($through);

        return DB::transaction(function () use ($through): LockChange {
            $this->numbering->holdLedger();
            $before = $this->closedThrough();

            $refusals = $this->closingRefusals($through, $before);

            if ($this->fiscalYear->isYearEnd($through)) {
                $refusals[] = Refusal::of(Reasons::YEAR_END_NEEDS_YEAR_CLOSE, sprintf('%s is the last day of fiscal year %d: close the year, which runs its checklist first.', $through, $this->fiscalYear->of($through)));
            } elseif (($open = $this->openYear($before)) !== null && $through > $this->fiscalYear->end($open)) {
                $refusals[] = Refusal::of(Reasons::YEAR_END_NEEDS_YEAR_CLOSE, sprintf('%s is after the last day of fiscal year %d, which is not closed: close the year first, which runs its checklist.', $through, $open));
            }

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            return $this->write(LockChange::CLOSE, $through, $before, null, null, null, Action::BOOKS_CLOSED, null);
        });
    }

    /**
     * Lower the lock date to the last day of an earlier month, or to nothing
     * closed (null), with a reason. When the lock passes back over the last
     * day of a fiscal year that was closed, the row names that year.
     *
     * @throws Refused
     */
    public function reopen(?string $through, string $reason): LockChange
    {
        if ($through !== null) {
            Dates::require($through);
        }

        return DB::transaction(function () use ($through, $reason): LockChange {
            $this->numbering->holdLedger();
            $before = $this->closedThrough();
            $refusals = [];

            if (trim($reason) === '') {
                $refusals[] = Refusal::of(Reasons::REASON_REQUIRED);
            }

            if ($through !== null && ! Dates::isMonthEnd($through)) {
                $refusals[] = Refusal::of(Reasons::NOT_A_MONTH_END, "{$through} is not the last day of a month.");
            }

            if ($before === null || ($through !== null && $through >= $before)) {
                $refusals[] = Refusal::of(Reasons::NOT_EARLIER_THAN_LOCK, $before === null
                    ? 'The books are not closed, so there is nothing to reopen.'
                    : "The books are closed through {$before}; reopening moves that date earlier.");
            }

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            /** @var string $before */
            $year = $this->reopenedYear($before, $through);

            return $this->write(LockChange::REOPEN, $through, $before, $year, trim($reason), null, Action::BOOKS_REOPENED, null);
        });
    }

    /**
     * The refusals shared by a close and a year close: a month end, later than
     * the lock date, not after today.
     *
     * @return list<Refusal>
     *
     * @internal for YearClose
     */
    public function closingRefusals(string $through, ?string $before): array
    {
        $refusals = [];

        if (! Dates::isMonthEnd($through)) {
            $refusals[] = Refusal::of(Reasons::NOT_A_MONTH_END, "{$through} is not the last day of a month.");
        }

        if ($before !== null && $through <= $before) {
            $refusals[] = Refusal::of(Reasons::NOT_LATER_THAN_LOCK, "The books are already closed through {$before}.");
        }

        if ($through > Clock::date()) {
            $refusals[] = Refusal::of(Reasons::PERIOD_NOT_ENDED, "{$through} has not passed yet.");
        }

        return $refusals;
    }

    /**
     * Write one lock change and its history line.
     *
     * @param  array<string, mixed>|null  $checklist
     * @param  array<string, mixed>|null  $record  what the history keeps beside the row (a year close's figures)
     *
     * @internal for YearClose
     */
    public function write(string $kind, ?string $through, ?string $before, ?int $fiscalYear, ?string $reason, ?array $checklist, string $action, ?array $record): LockChange
    {
        $change = LockChange::query()->create([
            'closed_through' => $through,
            'kind' => $kind,
            'fiscal_year' => $fiscalYear,
            'reason' => $reason,
            'checklist' => $checklist,
            'changed_by' => auth()->id(),
            'changed_at' => Clock::utc(),
        ]);

        History::record($action, Action::SUBJECT_LOCK, $change->id, ['closed_through' => $before], array_filter([
            'closed_through' => $through,
            'kind' => $kind,
            'fiscal_year' => $fiscalYear,
            'reason' => $reason,
            'checklist' => $checklist,
            'record' => $record,
        ], static fn (mixed $value): bool => $value !== null) + ['closed_through' => $through]);

        return $change;
    }

    /**
     * The first fiscal year that is not closed: the year of the day after the
     * lock date, or, when nothing is closed, the year of the books' start
     * (null when there is no opening entry either). A plain close never passes
     * over that year's last day: the year close does, with its checklist.
     */
    public function openYear(?string $closedThrough): ?int
    {
        $from = $closedThrough !== null ? Dates::addDays($closedThrough, 1) : $this->booksStart();

        return $from === null ? null : $this->fiscalYear->of($from);
    }

    /** The latest fiscal year whose last day the lock passes back over, if that year was closed; otherwise null. */
    private function reopenedYear(string $before, ?string $through): ?int
    {
        $year = $this->fiscalYear->of($before);

        if ($this->fiscalYear->end($year) > $before) {
            $year--;
        }

        $end = $this->fiscalYear->end($year);
        $passesBack = $through === null || $end > $through;

        // Only a year that was closed is reopened.
        return $passesBack && LockChange::query()->where('kind', LockChange::YEAR_CLOSE)->where('fiscal_year', $year)->exists() ? $year : null;
    }
}
