<?php

namespace App\Http\Controllers\Expenses;

use Anvil\Core\Clock;
use App\Expenses\DocumentReading;
use App\Expenses\ExpenseFilter;
use App\Expenses\ExpenseList;
use App\Expenses\Expenses;
use App\Expenses\ExpenseVoids;
use App\Expenses\Vendors;
use App\Http\Books\Figures;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseForm;
use App\Http\Expenses\ExpenseWords;
use App\Http\Expenses\LaterVoids;
use App\Http\Sales\ReadingDates;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Expenses (the expenses plan's sections C, G and K; mockups/books-0.8): the
 * list (BM128 to BM131), a new expense with its one question before it is
 * recorded (BM132 to BM145, BM158), and a document's own page (BM146 to
 * BM149). Every rule and figure is a service's (App\Expenses); the page's words
 * for a refusal are App\Http\Expenses\ExpenseWords'.
 */
class ExpensesController extends Controller
{
    /** The kinds the list can be asked for: value => words. */
    public const KINDS = [Expense::KIND_EXPENSE => 'Expenses', Expense::KIND_VENDOR_REFUND => 'Refunds', Expense::KIND_SALES_TAX_PAYMENT => 'Tax payments'];

    public function __construct(
        private readonly Expenses $expenses,
        private readonly Vendors $vendors,
        private readonly Lock $lock,
    ) {}

    /** The list: this month's documents unless other dates are asked for. */
    public function index(Request $request, ExpenseList $list, LaterVoids $laterVoids): Response
    {
        if (Expense::query()->doesntExist()) {
            return response()->view('expenses.empty', ['payables' => LedgerAccount::query()->where('role', 'payables')->first()]);
        }

        $today = Clock::date();
        $problems = new Problems;
        [$from, $to] = ReadingDates::between($request, substr($today, 0, 8).'01', Dates::monthEnd($today), 'x-from', 'x-to', $problems);
        $chart = ExpenseChoices::chart();
        $id = static fn (string $name): ?int => ctype_digit((string) ReadingDates::typed($request, $name)) ? (int) ReadingDates::typed($request, $name) : null;
        $kind = ReadingDates::typed($request, 'kind');
        $filter = $from === null || $to === null ? null : new ExpenseFilter(
            $from, $to, $id('vendor'), $id('account'), $id('money'), isset(self::KINDS[$kind]) ? $kind : null, $request->query('no_receipt') === '1', $request->query('void') === '1',
        );
        $report = $filter === null ? null : $list->read($filter, max(1, (int) $request->query('page', '1')));

        return response()->view('expenses.index', [
            'report' => $report,
            'laterVoids' => $filter === null || ! $filter->showVoids ? null : $laterVoids->for($filter),
            'today' => $today,
            'problems' => $problems,
            'typed' => ['from' => ReadingDates::shown($request, 'from', $from), 'to' => ReadingDates::shown($request, 'to', $to), 'vendor' => (string) $id('vendor'), 'account' => (string) $id('account'), 'money' => (string) $id('money'), 'kind' => (string) $kind, 'no_receipt' => $request->query('no_receipt') === '1', 'void' => $request->query('void') === '1'],
            'onAccount' => $filter?->lineAccountId === null ? null : $chart->get($filter->lineAccountId),
            'moneyAccount' => $filter?->moneyAccountId === null ? null : $chart->get($filter->moneyAccountId),
            'vendor' => $filter?->contactId === null ? null : Contact::query()->find($filter->contactId),
            'vendors' => ExpenseChoices::everyVendor(),
            'accounts' => ExpenseChoices::listedAccounts($chart),
            'moneyAccounts' => ExpenseChoices::moneyAccounts($chart, true),
        ]);
    }

    /** An empty form, one for a vendor (?vendor=), or the copy of a voided expense (?copy=). */
    public function create(Request $request, ExpenseVoids $voids): Response|RedirectResponse
    {
        $copy = $request->query('copy');

        if (is_string($copy) && ctype_digit($copy)) {
            $expense = Expense::query()->findOrFail((int) $copy);

            // Only a void expense is copied: while it stands, both would count.
            return $this->copiedFrom($expense->id) === null
                ? redirect()->route('expenses.show', $expense)
                : $this->page(ExpenseForm::fromCopy($voids->copyForm($expense)), new Problems);
        }

        $vendor = $request->query('vendor');

        return $this->page(ExpenseForm::blank(Clock::date(), is_string($vendor) && ctype_digit($vendor) ? $vendor : '')->withDefaultAccount($this->vendors), new Problems);
    }

    /**
     * The form, sent: a line added or taken away, its totals worked out, the question before it is recorded, back from
     * the question, or recorded.
     */
    public function store(Request $request): Response|RedirectResponse
    {
        $form = ExpenseForm::fromRequest($request)->withDefaultAccount($this->vendors);
        $action = $request->input('action');
        $problems = new Problems;

        if (is_string($request->input('remove')) && ctype_digit($request->input('remove'))) {
            return $this->page($form->withoutRow((int) $request->input('remove')), $problems);
        }

        if ($action === 'add') {
            if ($form->takesARow()) {
                return $this->page($form->withRow(), $problems);
            }

            $problems->add(Reasons::sentence(Reasons::TOO_MANY_LINES));

            return $this->page($form, $problems, 422);
        }

        if ($request->input('step') === 'confirm') {
            return $this->record($form, $problems);
        }

        return $action === 'record' ? $this->ask($form, $problems) : $this->page($form, $problems);
    }

    public function show(Expense $expense, DocumentReading $reading, ExpenseVoids $voids): Response
    {
        $read = $reading->expense($expense);
        $document = $read['document'];
        $standing = array_values(array_filter($read['refunds'], static fn (array $refund): bool => $refund['void_date'] === null));

        return response()->view('expenses.show', $read + [
            'recordedBy' => $document->recorded_by === null ? null : DB::table('users')->where('id', $document->recorded_by)->value('name'),
            'refundedMinor' => array_sum(array_map(static fn (array $refund): int => $refund['document']->amount_minor, $standing)),
            'closedThrough' => $this->lock->closedThrough(),
            'voidRefusals' => $read['void'] === null ? $voids->refusalsOn($document, Settling::startDate(Clock::date(), Dates::plain((string) $document->expense_date))) : [],
            'news' => session('news'),
        ]);
    }

    /** The question before it is recorded, or the form with everything that is refused. */
    private function ask(ExpenseForm $form, Problems $problems): Response
    {
        $preview = $this->expenses->preview($form->fields($problems));

        if ($problems->any() || $preview['refusals'] !== []) {
            ExpenseWords::refused($preview['refusals'], $form, $problems, ExpenseChoices::chart(), $this->lock->closedThrough());

            return $this->page($form, $problems, 422);
        }

        return $this->confirm($form, $preview['lines']);
    }

    private function record(ExpenseForm $form, Problems $problems): Response|RedirectResponse
    {
        $fields = $form->fields($problems);

        if ($problems->any()) {
            return $this->ask($form, new Problems);
        }

        try {
            $expense = $this->expenses->record($fields, $form->key);
        } catch (Refused $refused) {
            ExpenseWords::refused($refused->refusals(), $form, $problems, ExpenseChoices::chart(), $this->lock->closedThrough());

            return $this->page($form, $problems, 422);
        }

        $entry = LedgerEntry::query()->find($expense->entry_id, ['id', 'number']);

        return redirect()->route('expenses.show', $expense)->with('news', [
            'done' => "{$expense->label()} was recorded", 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $expense->wasRecentlyCreated,
        ]);
    }

    /**
     * "Record this expense?": what it posts, line by line, and that it is recorded once.
     *
     * @param  non-empty-list<LineInput>  $lines  what Expenses::preview() says the entry would hold, the money account first
     */
    private function confirm(ExpenseForm $form, array $lines): Response
    {
        $chart = ExpenseChoices::chart();
        $date = Dates::words($form->date);
        [$money, $placed] = [$chart[$lines[0]->account], array_slice($lines, 1)];
        $vendor = $form->vendor === '' ? null : Contact::query()->find((int) $form->vendor);
        $amount = Settling::words(abs($lines[0]->amountMinor));
        $method = ExpenseWords::method($form->method === '' ? null : $form->method, null);
        $points = [sprintf(
            'It posts to the books on %s: %s by %s, %s%s.',
            $date,
            ExpenseWords::moves($money, $lines[0]->amountMinor),
            $amount,
            count($placed) === 1 ? ExpenseWords::moves($chart[$placed[0]->account], $placed[0]->amountMinor).' by the same' : 'and each line\'s account by its amount',
            $vendor === null ? '' : ", {$vendor->name} named on every line",
        )];

        array_push($points, ...self::notExpenses(array_map(static fn (LineInput $line): LedgerAccount => $chart[$line->account], $placed)));

        if ($vendor === null) {
            $points[] = 'It names no vendor, so no line names a contact.';
        } elseif (! $vendor->is_vendor) {
            $points[] = "{$vendor->name} is marked a vendor when it is recorded.";
        }

        if ($form->copiedFrom !== null) {
            $points[] = "It is kept as the copy of Expense {$form->copiedFrom}, which is void.";
        }

        $points[] = 'It takes the next expense number when it is recorded.';
        $points[] = 'It is recorded once and never edited: a mistake is corrected by voiding it, or by "Void and copy".';
        $isDraw = array_filter($placed, static fn (LineInput $line): bool => $chart[$line->account]->subtype === 'owners_draws') !== [];

        return response()->view('invoicing.settle.confirm', [
            'title' => 'Record this expense?',
            'eyebrow' => 'Expenses',
            'facts' => array_values(array_filter([
                ['Date', $date, $form->date],
                ['Paid from', ExpenseWords::account($money), null],
                ['Vendor', $vendor === null ? 'No vendor' : $vendor->name, null],
                $method === '' ? null : ['Method', $method, null],
                $form->reference === '' ? null : ['Reference', $form->reference, null],
                ['Amount', $amount, null],
                $form->memo === '' ? null : ['Memo', $form->memo, null],
            ])),
            'points' => $points,
            'posts' => array_map(static fn (LineInput $line, int $index): array => Settling::line((int) $line->account, $line->contactId, $line->amountMinor) + ['kind' => $index === 0 ? null : ExpenseWords::lineKind($chart[$line->account])], $lines, array_keys($lines)),
            'postsTitle' => 'The entry, line by line',
            'postsNote' => 'The money line comes first. One ledger line for each line of the form, in its order, never netted by account, so each line\'s memo stays.'
                .($isDraw ? ' Money the owner puts in is not recorded here: it stays a journal entry.' : ''),
            'action' => route('expenses.store'),
            'hidden' => $form->hidden(),
            'button' => 'Record the expense',
            'back' => 'Back to the form, as typed',
        ]);
    }

    /**
     * What the lines that are not expenses do instead, and which lines are expenses; nothing when every line is one.
     *
     * @param  list<LedgerAccount>  $accounts  the lines' accounts, in order
     * @return list<string>
     */
    private static function notExpenses(array $accounts): array
    {
        $effect = static fn (LedgerAccount $account): string => match (true) {
            $account->subtype === 'owners_draws' => 'It is money you took out of the business, so it lowers equity, not profit, and it is not on the income statement.',
            $account->type === 'income' => 'It lowers income, and so profit, on the income statement.',
            default => 'It does not lower profit, and it is not on the income statement.',
        };

        if (count($accounts) === 1) {
            $kind = ExpenseWords::lineKind($accounts[0]);

            return $kind === null ? [] : ["{$kind} {$effect($accounts[0])}"];
        }

        $points = $expenses = [];

        foreach ($accounts as $index => $account) {
            if ($account->type === 'expense') {
                $expenses[] = (string) ($index + 1);
            } else {
                $points[] = sprintf('Line %d, %s, is %s. %s', $index + 1, ExpenseWords::account($account), ExpenseWords::kind($account), $effect($account));
            }
        }

        if ($points !== [] && $expenses !== []) {
            $last = array_pop($expenses);
            $points[count($points) - 1] .= $expenses === [] ? " Line {$last} is an expense." : ' Lines '.implode(', ', $expenses)." and {$last} are expenses.";
        }

        return $points;
    }

    private function page(ExpenseForm $form, Problems $problems, int $code = 200): Response
    {
        $chart = ExpenseChoices::chart();

        return response()->view('expenses.form', [
            'form' => $form,
            'placed' => $form->placed(),
            'problems' => $problems,
            'chart' => $chart,
            'moneyAccounts' => ExpenseChoices::moneyAccounts($chart),
            'lineAccounts' => ExpenseChoices::lineAccounts($chart),
            'vendors' => ExpenseChoices::vendors($form->vendor),
            'methods' => ExpenseChoices::methods(),
            'closedThrough' => $this->lock->closedThrough(),
            'copied' => $form->copiedFrom === null ? null : $this->copiedFrom($form->copiedFrom),
        ], $code);
    }

    /** @return array{label: string, id: int, void_date: string, entry: LedgerEntry, note: string}|null the void expense a copy corrects */
    private function copiedFrom(int $id): ?array
    {
        $expense = Expense::query()->where('kind', Expense::KIND_EXPENSE)->find($id);
        $void = $expense === null ? null : app(DocumentReading::class)->expense($expense)['void'];

        if ($expense === null || $void === null) {
            return null;
        }

        $was = Dates::plain((string) $expense->expense_date);
        $starts = app(ExpenseVoids::class)->copyForm($expense)['expense_date'];

        return [
            'label' => $expense->label(), 'id' => $expense->id, 'void_date' => $void['date'], 'entry' => $void['entry'],
            'note' => $starts === $was ? '' : 'Its date, '.Figures::words($was).', is in closed books, so the copy is dated '.Figures::words($starts).'. ',
        ];
    }
}
