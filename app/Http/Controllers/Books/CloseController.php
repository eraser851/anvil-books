<?php

namespace App\Http\Controllers\Books;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Banking\StatementReading;
use App\Bills\BillsHome;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Invoicing\InvoiceDrafts;
use App\Ledger\Balances;
use App\Ledger\Dates;
use App\Ledger\FiscalYear;
use App\Ledger\LedgerCheckRecord;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reports\Earnings;
use App\Ledger\YearClose;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use App\Models\LockChange;
use App\Models\Schedule;
use App\Recurring\Answers;
use App\Recurring\DueLine;
use App\Recurring\DueList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Close the books (mockups/books-0.6: close, close-empty, year-close,
 * year-close-blocked, reopen, reopen-no-reason): the lock date and every
 * change of it, closing through a month end, the year close with its
 * checklist, and reopening with a reason. The rules are App\Ledger\Lock's
 * and App\Ledger\YearClose's; this page only offers the dates they take.
 */
class CloseController extends Controller
{
    /** How many earlier month ends the reopen list offers. */
    private const REOPEN_CHOICES = 24;

    public function __construct(
        private readonly Lock $lock,
        private readonly FiscalYear $fiscalYear,
    ) {}

    public function index(): Response
    {
        $closedThrough = $this->lock->closedThrough();
        $history = LockChange::query()->orderByDesc('id')->get();
        $last = $history->first();
        $year = $this->lock->openYear($closedThrough);
        $yearToClose = $year !== null && $this->fiscalYear->end($year) < Clock::date() ? $year : null;

        return response()->view($closedThrough === null && $history->isEmpty() ? 'books.close.empty' : 'books.close.index', [
            'closedThrough' => $closedThrough,
            'since' => $last === null ? null : Clock::local($last->changed_at)->format('Y-m-d'),
            'history' => $history,
            'monthEnds' => $monthEnds = $this->monthEndsToClose($closedThrough),
            'reconciled' => app(StatementReading::class)->accounts(),
            'before' => $monthEnds === [] ? $closedThrough : max($monthEnds),
            'yearToClose' => $yearToClose,
            'startMonth' => $this->fiscalYear->startMonth,
            'thisYear' => $this->fiscalYear->of(Clock::date()),
            'closedYear' => $closedThrough !== null && $this->fiscalYear->isYearEnd($closedThrough) ? $this->fiscalYear->of($closedThrough) : null,
        ]);
    }

    public function close(Request $request): RedirectResponse|Response
    {
        $through = (string) $request->input('through', '');

        // A form sent without a date (or with one that is not a date) is refused, not a server error.
        if (! Dates::isDate($through)) {
            return redirect()->route('close')->with('refused', ['Choose the month end to close the books through.']);
        }

        try {
            $this->lock->close($through);
        } catch (Refused $refused) {
            return redirect()->route('close')->with('refused', array_map(static fn ($refusal): string => $refusal->sentence, $refused->refusals()));
        }

        return redirect()->route('close')->with('status', 'The books are closed through '.Dates::words($through).'.');
    }

    public function year(int $year, YearClose $yearClose, LedgerCheckRecord $check): Response
    {
        $checklist = $yearClose->checklist($year);
        $start = $this->fiscalYear->start($year);
        $end = $this->fiscalYear->end($year);

        return response()->view('books.close.year', [
            'year' => $year,
            'start' => $start,
            'end' => $end,
            'checklist' => $checklist,
            'closedThrough' => $this->lock->closedThrough(),
            'alreadyClosed' => ($closed = $this->lock->closedThrough()) !== null && $closed >= $end,
            'ended' => $end < Clock::date(),
            'totals' => app(Balances::class)->trialBalanceTotals($end),
            'drafts' => $this->draftsDatedIn($start, $end),
            'openBills' => app(BillsHome::class)->openAt($end),
            'recurringDue' => $this->recurringDue($start, $end),
            'opening' => LedgerEntry::query()->where('kind', 'opening')->first(),
            'entries' => LedgerEntry::query()->count(),
            'first' => LedgerEntry::query()->where('kind', '!=', 'opening')->orderBy('id')->value('number'),
            'last' => LedgerEntry::query()->where('kind', '!=', 'opening')->orderByDesc('id')->first(),
            'netIncome' => app(Balances::class)->netIncome($start, $end),
            // As the balance sheet of the next year's first day has it: every year before that day.
            'retainedEarnings' => app(Earnings::class)->on(Dates::addDays($end, 1))['total'],
            'nextStart' => Dates::addDays($end, 1),
            'refused' => session('refused', []),
        ]);
    }

    /**
     * The drafts that keep the year from closing, as its check counts them (NoDraftDatedInYear): journal drafts not
     * posted and invoice drafts not issued, by date, each with the schedule it was made from when it was.
     *
     * @return list<array{url: string, name: string, date: string, amount: Money|null, invoice: bool, schedule: Schedule|null}>
     */
    private function draftsDatedIn(string $start, string $end): array
    {
        $answers = app(Answers::class);
        $rows = [];

        foreach (JournalDraft::query()->whereNull('posted_entry_id')->whereBetween('entry_date', [$start, $end])->with('lines')->orderBy('id')->get() as $draft) {
            $rows[] = [
                'url' => route('journal.edit', $draft),
                'name' => (string) $draft->memo === '' ? 'a draft with no memo' : $draft->memo,
                'date' => Dates::plain((string) $draft->entry_date),
                'amount' => Money::ofMinor((int) $draft->lines->sum(static fn ($line): int => max(0, (int) $line->amount_minor))),
                'invoice' => false,
                'schedule' => $answers->naming($draft)?->schedule,
            ];
        }

        foreach (InvoiceDraft::query()->whereNull('issued_invoice_id')->whereBetween('issue_date', [$start, $end])->orderBy('id')->get() as $draft) {
            $view = app(InvoiceDrafts::class)->view($draft);
            $rows[] = [
                'url' => route('sales.drafts.edit', $draft),
                'name' => $view->contact === null ? 'an invoice draft with no customer' : "the invoice draft for {$view->contact->name}",
                'date' => Dates::plain((string) $draft->issue_date),
                // As the list of invoices has it: none while a line is not filled in or a rate is missing.
                'amount' => $view->figures->complete && ! $view->figures->rateMissing && $view->figures->totalMinor !== 0 ? Money::ofMinor($view->figures->totalMinor) : null,
                'invoice' => true,
                'schedule' => $answers->naming($draft)?->schedule,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        return $rows;
    }

    /**
     * What was still due under Recurring on the year's last day, or is today in a year that has not ended (App\Recurring\DueList):
     * read each time and kept nowhere, and it stops nothing. Null while there is no schedule.
     *
     * @return array{lines: list<DueLine>, earlier: bool}|null earlier: whether a date is of a year before
     */
    private function recurringDue(string $start, string $end): ?array
    {
        if (! Schedule::query()->exists()) {
            return null;
        }

        $lines = app(DueList::class)->on(min($end, Clock::date()));

        return ['lines' => $lines, 'earlier' => $lines !== [] && $lines[0]->dueDate < $start];
    }

    public function closeYear(int $year, YearClose $yearClose): RedirectResponse
    {
        try {
            $yearClose->close($year);
        } catch (Refused $refused) {
            return redirect()->route('close.year', $year)->with('refused', array_map(static fn ($refusal): string => $refusal->sentence, $refused->refusals()));
        }

        return redirect()->route('close')->with('status', "The year {$year} is closed through ".Dates::words($this->fiscalYear->end($year)).'.');
    }

    public function reopenForm(): Response|RedirectResponse
    {
        if ($this->lock->closedThrough() === null) {
            return redirect()->route('close');
        }

        return $this->reopenPage(new Problems, null, '');
    }

    public function reopen(Request $request): Response|RedirectResponse
    {
        $closedThrough = $this->lock->closedThrough();

        if ($closedThrough === null) {
            return redirect()->route('close');
        }

        $through = (string) $request->input('through', '');
        $through = $through === 'nothing' ? null : $through;
        $reason = (string) $request->input('reason', '');

        // A form sent without a date (or with one that is not a date) is refused, not a server error.
        if ($through !== null && ! Dates::isDate($through)) {
            return $this->reopenPage((new Problems)->add('Choose the date to reopen the books to.', 'ro-to'), null, $reason, 422);
        }

        try {
            $this->lock->reopen($through, $reason);
        } catch (Refused $refused) {
            $problems = new Problems;

            foreach ($refused->refusals() as $refusal) {
                if ($refusal->reason === Reasons::REASON_REQUIRED) {
                    $problems->add('Give a reason for reopening. It is kept with the change.', 'ro-reason');
                } else {
                    $problems->add($refusal->sentence, 'ro-to');
                }
            }

            return $this->reopenPage($problems, $through, $reason, 422);
        }

        return redirect()->route('close')->with('status', $through === null ? 'The books are open: nothing is closed.' : 'The books are reopened: closed through '.Dates::words($through).'.');
    }

    private function reopenPage(Problems $problems, ?string $chosen, string $reason, int $code = 200): Response
    {
        $closedThrough = (string) $this->lock->closedThrough();
        $choices = [];
        $start = $this->lock->booksStart();
        $date = Dates::monthEnd(Dates::addDays(substr($closedThrough, 0, 8).'01', -1));

        while (count($choices) < self::REOPEN_CHOICES && ($start === null || $date >= Dates::addDays($start, -1))) {
            $choices[] = $date;
            $date = Dates::monthEnd(Dates::addDays(substr($date, 0, 8).'01', -1));
        }

        return response()->view('books.close.reopen', [
            'closedThrough' => $closedThrough,
            'closedYear' => $this->fiscalYear->isYearEnd($closedThrough) ? $this->fiscalYear->of($closedThrough) : null,
            'choices' => $choices,
            'chosen' => $chosen ?? ($choices[0] ?? 'nothing'),
            'reason' => $reason,
            'problems' => $problems,
        ], $code);
    }

    /**
     * The month ends that can be closed through: after the lock date (or from
     * the books' start), passed already, and not past the end of a fiscal year
     * that is not closed (that one is closed with its checklist).
     *
     * @return list<string>
     */
    private function monthEndsToClose(?string $closedThrough): array
    {
        $from = $closedThrough !== null ? Dates::addDays($closedThrough, 1) : $this->lock->booksStart();

        if ($from === null) {
            return [];
        }

        $year = $this->lock->openYear($closedThrough);
        $yearEnd = $year === null ? null : $this->fiscalYear->end($year);
        $today = Clock::date();
        $months = [];

        for ($date = Dates::monthEnd($from); $date < $today && count($months) < 36; $date = Dates::monthEnd(Dates::addDays($date, 1))) {
            if ($yearEnd !== null && $date >= $yearEnd) {
                break;
            }

            $months[] = $date;
        }

        return $months;
    }
}
