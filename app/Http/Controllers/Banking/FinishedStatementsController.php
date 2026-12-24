<?php

namespace App\Http\Controllers\Banking;

use App\Banking\Reconciliations;
use App\Banking\StatementReading;
use App\Http\Banking\BankNews;
use App\Http\Banking\BankPages;
use App\Http\Banking\StatementWords;
use App\Http\Books\Figures;
use App\Http\Books\Problems;
use App\Http\Controllers\Books\JournalController;
use App\Http\Controllers\Books\ReportsController;
use App\Http\Controllers\Controller;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\BankAccount;
use App\Models\BankStart;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Reconciliation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A finished statement (mockups/books-0.9: reconcile-report,
 * reconcile-report-since, reconcile-undo, reconcile-undo-refused): its report,
 * on the page, as CSV and as it prints; what was recorded since; and undoing
 * the latest, asked and answered on one page. Undoing needs no request key: a
 * statement is undone once, and the same form sent again finds that undo.
 */
class FinishedStatementsController extends Controller
{
    public function __construct(
        private readonly Reconciliations $statements,
        private readonly StatementReading $reading,
    ) {}

    public function show(Request $request, Reconciliation $statement): Response
    {
        $account = LedgerAccount::query()->findOrFail($statement->account_id);
        $report = $this->reading->report($statement);
        $end = Dates::plain($statement->end_date);

        if ($request->query('format') === 'csv') {
            abort_if($report === null, 404);

            return JournalController::csv($report->csv(), "reconciliation-{$account->code}-{$end}.csv");
        }

        $latest = $this->reading->latest($account->id);

        return response()->view('bank.statements.show', [
            'statement' => $statement, 'account' => $account, 'end' => $end, 'undo' => $statement->undo, 'report' => $report,
            'sums' => $report === null ? null : StatementWords::sums($report), 'inTheBooks' => $report === null ? null : StatementWords::inTheBooks($report),
            'since' => $report === null ? [] : array_values(BankPages::inTheBooks($report->recordedSince)),
            'lastEntry' => $statement->last_entry_id === 0 ? null : LedgerEntry::query()->whereKey($statement->last_entry_id)->value('number'),
            'names' => BankPages::names([$statement->finished_by, $statement->undo?->undone_by]),
            'lastFour' => BankAccount::query()->where('account_id', $account->id)->value('last_four'),
            'business' => ReportsController::business(),
            'latest' => $latest, 'statements' => $this->reading->all($account->id),
        ]);
    }

    public function undoForm(Reconciliation $statement): Response|RedirectResponse
    {
        return $statement->undo()->exists() ? redirect()->route('bank.statements.show', $statement) : $this->undoPage($statement, '', new Problems);
    }

    public function undo(Request $request, Reconciliation $statement): Response|RedirectResponse
    {
        $reason = is_string($request->input('reason')) ? trim((string) $request->input('reason')) : '';

        try {
            $undo = $this->statements->undo($statement, $reason);
        } catch (Refused $refused) {
            $problems = new Problems;
            Settling::refused($refused->refusals(), $problems, [Reasons::REASON_REQUIRED => 'u-reason', Reasons::TOO_LONG => 'u-reason']);

            return $this->undoPage($statement, $reason, $problems, 422);
        }

        $end = Figures::words(Dates::plain($statement->end_date));

        return redirect()->route('bank.statements.show', $statement)->with(BankNews::KEY, $undo->wasRecentlyCreated
            ? BankNews::of('success', "The statement of {$end} is undone.", ['Its matches stay, and can be taken off again. Nothing was posted.'], [], ['text' => 'The account\'s bank lines', 'href' => route('bank.account', $statement->account_id)])
            : BankNews::of('info', 'This statement was undone already.', ['It was undone once.']));
    }

    private function undoPage(Reconciliation $statement, string $reason, Problems $problems, int $code = 200): Response
    {
        $account = LedgerAccount::query()->findOrFail($statement->account_id);
        $all = $this->reading->all($account->id);
        $end = Dates::plain($statement->end_date);
        // Where the account is reconciled to once this one is undone: the end of the one that stands before it, or its start.
        $before = array_filter(array_map(static fn (Reconciliation $one): string => $one->undo === null ? Dates::plain($one->end_date) : '', $all), static fn (string $date): bool => $date !== '' && $date < $end);

        return response()->view('bank.statements.undo', [
            'statement' => $statement, 'account' => $account, 'end' => $end, 'reason' => $reason, 'problems' => $problems,
            'stays' => $this->statements->undoRefusalsOn($statement),
            'before' => $before === [] ? null : max($before),
            'start' => BankStart::query()->where('account_id', $account->id)->whereDoesntHave('removal')->first(),
            'names' => BankPages::names([$statement->finished_by]), 'statements' => $all, 'latest' => $this->reading->latest($account->id),
        ], $code);
    }
}
