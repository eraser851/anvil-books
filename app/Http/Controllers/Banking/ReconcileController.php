<?php

namespace App\Http\Controllers\Banking;

use App\Banking\BankStartReading;
use App\Banking\BankStatement;
use App\Banking\Reconciliations;
use App\Banking\StatementReading;
use App\Expenses\ExpenseAccounts;
use App\Http\Banking\BankNews;
use App\Http\Banking\BankPages;
use App\Http\Banking\ReconcileForm;
use App\Http\Banking\StatementWords;
use App\Http\Books\Figures;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Refused;
use App\Models\BankStart;
use App\Models\LedgerAccount;
use App\Models\Reconciliation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Agreeing a bank's statement with the books (mockups/books-0.9: reconcile-form,
 * reconcile-form-card, reconcile-form-refused, reconcile-work, reconcile-off,
 * reconcile-straddle, reconcile-ready, reconcile-question): the end date and
 * the closing balance, how the statement stands, and finishing it. All of it is
 * App\Banking\Reconciliations': the working page and the question ask
 * preview(), which writes nothing. The question's form carries a request key,
 * so a statement sent twice is finished once.
 */
class ReconcileController extends Controller
{
    public function __construct(
        private readonly Reconciliations $statements,
        private readonly StatementReading $reading,
        private readonly BankStartReading $starts,
    ) {}

    /** The form; or, with a statement named in the address, how that one stands. */
    public function show(Request $request, LedgerAccount $account): Response|RedirectResponse
    {
        $start = $this->startOf($account);

        if ($start instanceof RedirectResponse) {
            return $start;
        }

        $form = ReconcileForm::read($request, $account);

        if ($form->isEmpty() || $request->query('change') === '1') {
            return $this->form($form, $start, new Problems);
        }

        $statement = $this->read($form, $problems = new Problems);

        return $statement === null ? $this->form($form, $start, $problems, 422) : $this->work($form, $statement);
    }

    /** "Finish this statement": the question, then the statement finished once it is answered. */
    public function store(Request $request, LedgerAccount $account, Lock $lock): Response|RedirectResponse
    {
        $start = $this->startOf($account);

        if ($start instanceof RedirectResponse) {
            return $start;
        }

        $form = ReconcileForm::read($request, $account);
        $problems = new Problems;

        if ($request->input('step') === 'edit') {
            return redirect()->route('bank.reconcile', [$account] + $form->named());
        }

        if ($request->input('step') === 'confirm') {
            $fields = $form->fields($problems);

            try {
                if (! $problems->any()) {
                    return $this->finished($account, $this->statements->finish($fields, $form->key));
                }
            } catch (Refused) {
                // Asked again below: what stands in the way is on the form, or on the working page.
            }

            $problems = new Problems;
        }

        $statement = $this->read($form, $problems);

        return match (true) {
            $statement === null => $this->form($form, $start, $problems, 422),
            ! $statement->canBeFinished() => $this->work($form, $statement, 422),
            default => $this->question($form, $statement, $lock->closedThrough()),
        };
    }

    /** The statement the form names, whether or not it can be finished yet; null when the form itself is refused. */
    private function read(ReconcileForm $form, Problems $problems): ?BankStatement
    {
        $asked = $this->statements->preview($form->fields($problems));
        ReconcileForm::refused($asked['refusals'], $problems);

        return $problems->any() ? null : $asked['statement'];
    }

    private function finished(LedgerAccount $account, Reconciliation $statement): RedirectResponse
    {
        $name = BankPages::account($account);
        $end = Figures::words(Dates::plain($statement->end_date));

        return redirect()->route('bank.statements.show', $statement)->with(BankNews::KEY, $statement->wasRecentlyCreated
            ? BankNews::of('success', "The statement of {$end} is finished.", ["{$name} is reconciled through {$end}. Nothing was posted."])
            : BankNews::of('info', 'This form was sent already.', [$statement->undo()->exists() ? 'The statement was finished once, and has been undone since.' : 'The statement was finished once.']));
    }

    private function form(ReconcileForm $form, BankStart $start, Problems $problems, int $code = 200): Response
    {
        return response()->view('bank.statements.form', [
            'form' => $form, 'account' => $form->account, 'start' => $start, 'problems' => $problems,
            'offered' => $this->reading->offered($start), 'statements' => $this->reading->all($form->account->id), 'latest' => $this->reading->latest($form->account->id),
        ], $code);
    }

    private function work(ReconcileForm $form, BankStatement $statement, int $code = 200): Response
    {
        return response()->view('bank.statements.work', [
            'form' => $form, 'account' => $form->account, 'statement' => $statement, 'refused' => $code !== 200,
            'sums' => StatementWords::sums($statement), 'inTheBooks' => StatementWords::inTheBooks($statement), 'compared' => StatementWords::days($statement),
        ], $code);
    }

    private function question(ReconcileForm $form, BankStatement $statement, ?string $closedThrough): Response
    {
        $account = $form->account;
        $end = Figures::words($statement->endDate);
        $outstanding = count($statement->outstanding);

        return response()->view('invoicing.settle.confirm', [
            'title' => "Finish the statement of {$end}?",
            'eyebrow' => BankPages::account($account),
            'facts' => array_values(array_filter([
                ['Account', BankPages::account($account), null],
                ['The statement ends on', $end, $statement->endDate],
                ['Closing balance', BankPages::balanceWords($account, (int) $statement->closing), null],
                ['The books\' balance', BankPages::balanceWords($account, $statement->books), null],
                ['Outstanding', $outstanding === 0 ? 'Nothing' : "{$outstanding}, ".Settling::plain($statement->outstandingTotal()), null],
                $statement->straddling === [] ? null : ['On the other side of the end date', count($statement->straddling).', '.Settling::plain($statement->straddlingTotal()), null],
                ['Bank lines', count($statement->lines) === 0 ? 'None on this statement' : count($statement->lines).', all matched', null],
            ])),
            'points' => [
                ($statement->lines === [] ? 'It has no bank lines' : 'Its '.count($statement->lines).' '.(count($statement->lines) === 1 ? 'bank line and its match are locked: the match cannot be taken off' : 'bank lines and their matches are locked: a match cannot be taken off')).", and no other bank line dated by {$end} can come in.",
                'What is on it can no longer be voided.'.($closedThrough !== null && $closedThrough >= $statement->endDate ? '' : " An entry can still be posted with a date by {$end} while the books are open there: it shows as outstanding."),
                'It posts nothing and does not close the books.',
                'It can be undone, with a reason, until a later statement of this account is finished.',
            ],
            'posts' => null,
            'postsTitle' => '',
            'postsNote' => null,
            'action' => route('bank.reconcile.store', $account),
            'hidden' => ['key' => $form->key] + $form->named(),
            'button' => 'Finish the statement',
            'back' => 'Back to the working page',
        ]);
    }

    /** The account's bank start, or the way to where one is given. Another kind of account has no such page. */
    private function startOf(LedgerAccount $account): BankStart|RedirectResponse
    {
        abort_unless(in_array($account->subtype, ExpenseAccounts::MONEY_SUBTYPES, true), 404);

        return $this->starts->standing($account->id) ?? redirect()->route('bank');
    }
}
