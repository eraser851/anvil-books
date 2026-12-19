<?php

namespace App\Ledger;

use App\History\Action;
use App\Models\LedgerEntry;
use App\Models\LockChange;
use Illuminate\Support\Facades\DB;

/**
 * The year close (the framework plan's section F): a lock at the fiscal
 * year's last day, after a checklist that must pass. It writes one row of
 * lock_changes (kind year_close, the year, the checklist with each item's
 * value) and one history line, which also keeps the figures of the close:
 * how many entries were posted, the last number, the trial balance's totals
 * and the year's net income as they stood.
 *
 * Retained earnings are worked out on every report (F10): no closing entry is
 * written, so reopening a year changes nothing in the ledger.
 *
 * Like the other lock changes it joins the caller's transaction when one is
 * open, never commits on its own, and holds the ledger's writer lock.
 */
final class YearClose
{
    public function __construct(
        private readonly Numbering $numbering,
        private readonly FiscalYear $fiscalYear,
        private readonly Lock $lock,
        private readonly YearCloseChecks $checks,
        private readonly Balances $balances,
    ) {}

    /**
     * The checklist for a year as it stands now, without closing anything: key => result.
     *
     * @return array<string, YearCloseResult>
     */
    public function checklist(int $year): array
    {
        $start = $this->fiscalYear->start($year);
        $end = $this->fiscalYear->end($year);
        $results = [];

        foreach ($this->checks->all() as $check) {
            $results[$check->key()] = $check->run($year, $start, $end);
        }

        return $results;
    }

    /**
     * Close a fiscal year: lock the books through its last day.
     *
     * @throws Refused the date is not later than the lock date or has not passed, an earlier fiscal year is not closed, or an item of the checklist fails
     */
    public function close(int $year): LockChange
    {
        return DB::transaction(function () use ($year): LockChange {
            $this->numbering->holdLedger();

            $end = $this->fiscalYear->end($year);
            $before = $this->lock->closedThrough();
            $refusals = $this->lock->closingRefusals($end, $before);

            // Years close in order: a later year's close would pass over the last day of the open one
            // without its checklist (the rule a plain close keeps too; see Lock::close()).
            if (($open = $this->lock->openYear($before)) !== null && $year > $open) {
                $refusals[] = Refusal::of(Reasons::YEAR_END_NEEDS_YEAR_CLOSE, sprintf('Fiscal year %d is not closed: close it first, which runs its checklist, then close %d.', $open, $year));
            }

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            $checklist = [];

            foreach ($this->checklist($year) as $key => $result) {
                $checklist[$key] = $result->value;

                if (! $result->passes) {
                    $refusals[] = Refusal::of(Reasons::CHECKLIST_FAILED, $result->problem ?? "The checklist item {$key} does not pass.");
                }
            }

            if ($refusals !== []) {
                throw new Refused($refusals);
            }

            $totals = $this->balances->trialBalanceTotals($end);
            $record = [
                'entries_posted' => LedgerEntry::query()->count(),
                'last_number' => LedgerEntry::query()->orderByDesc('id')->value('number'),
                'trial_balance_totals' => [$totals['debits']->minor(), $totals['credits']->minor()],
                'net_income_of_the_year' => $this->balances->netIncome($this->fiscalYear->start($year), $end)->minor(),
            ];

            return $this->lock->write(LockChange::YEAR_CLOSE, $end, $before, $year, null, $checklist, Action::YEAR_CLOSED, $record);
        });
    }
}
