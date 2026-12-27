<?php

namespace App\Http\Controllers\Expenses;

use Anvil\Core\Clock;
use App\Bills\BillMoney;
use App\Bills\OpenBillNotices;
use App\Bills\PayablesSettings;
use App\Expenses\DocumentReading;
use App\Expenses\ExpenseFilter;
use App\Expenses\ExpenseList;
use App\Expenses\ExpenseRows;
use App\Expenses\Expenses;
use App\Expenses\ExpenseVoids;
use App\Expenses\Receipts;
use App\Expenses\Vendors;
use App\Http\Bills\OpenBillWords;
use App\Http\Books\Figures;
use App\Http\Books\Problems;
use App\Http\Controllers\Books\JournalController;
use App\Http\Expenses\DocumentPages;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseForm;
use App\Http\Expenses\FormWords;
use App\Http\Expenses\LaterVoids;
use App\Http\Sales\ReadingDates;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Receipt;
use App\Models\VendorCreditRefund;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\HtmlString;

/**
 * Expenses (the expenses plan's sections C, G and K; mockups/books-0.8): the
 * list (BM128 to BM131), a new expense with its one question before it is
 * recorded (BM132 to BM145, BM158), and a document's own page (BM146 to
 * BM149). Every rule and figure is a service's (App\Expenses); the page's words
 * for a refusal are App\Http\Expenses\ExpenseWords', and what a form, a refund's
 * and a tax payment's share is MoneyOutController's.
 */
class ExpensesController extends MoneyOutController
{
    protected const KIND = Expense::KIND_EXPENSE;

    protected const TAKES_RECEIPTS = true;

    /** The kinds the list can be asked for: value => words. The two of bills are offered once bills have a start date. */
    public const KINDS = [
        Expense::KIND_EXPENSE => 'Expenses', BillPayment::DOCUMENT_TYPE => 'Payments of bills', Expense::KIND_VENDOR_REFUND => 'Refunds',
        VendorCreditRefund::DOCUMENT_TYPE => 'Vendor credits refunded', Expense::KIND_SALES_TAX_PAYMENT => 'Tax payments',
    ];

    public function __construct(
        private readonly Expenses $expenses,
        private readonly Vendors $vendors,
        private readonly PayablesSettings $payables,
        Lock $lock,
    ) {
        parent::__construct($lock);
    }

    /** The list: this month's documents unless other dates are asked for. ?format=csv is every line of them as a CSV (ExpenseList::csv()). Dates that can't be read are said at their fields (422). */
    public function index(Request $request, ExpenseList $list, LaterVoids $laterVoids): Response
    {
        if (! ExpenseRows::exist()) {
            return response()->view('expenses.empty', ['payables' => LedgerAccount::query()->where('role', 'payables')->first(), 'billsStart' => $this->payables->startDate()]);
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

        if ($filter !== null && $request->query('format') === 'csv') {
            return JournalController::csv($list->csv($filter), "expenses-{$from}-to-{$to}.csv");
        }

        $billsStart = $this->payables->startDate();
        $report = $filter === null ? null : $list->read($filter, max(1, (int) $request->query('page', '1')));

        return response()->view('expenses.index', [
            'report' => $report,
            'billsStart' => $billsStart,
            'kinds' => array_filter(self::KINDS, static fn (string $kind): bool => $billsStart !== null || ! BillMoney::isKind($kind), ARRAY_FILTER_USE_KEY),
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
        ], $filter === null ? 422 : 200);
    }

    /** An empty form, one for a vendor (?vendor=) or paid from an account (?money=), or the copy of a voided expense (?copy=). */
    public function create(Request $request, ExpenseVoids $voids): Response|RedirectResponse
    {
        $copy = $request->query('copy');

        if (is_string($copy) && ctype_digit($copy)) {
            $expense = Expense::query()->findOrFail((int) $copy);

            // Only a void expense is copied: while it stands, both would count.
            return $this->copiedFrom($expense->id) === null
                ? redirect()->route('expenses.show', $expense)
                : $this->page(ExpenseForm::fromCopy($voids->copyForm($expense), Receipts::of($expense)->modelKeys()), new Problems);
        }

        $given = static fn (string $name): string => is_string($request->query($name)) && ctype_digit($request->query($name)) ? $request->query($name) : '';

        return $this->page(ExpenseForm::blank(Clock::date(), $given('vendor'), $given('money'))->withDefaultAccount($this->vendors), new Problems);
    }

    public function show(Expense $expense, DocumentPages $pages): Response
    {
        return $pages->expense($expense);
    }

    protected function sent(Request $request): ExpenseForm
    {
        return parent::sent($request)->withDefaultAccount($this->vendors);
    }

    protected function preview(array $fields): array
    {
        return $this->expenses->preview($fields);
    }

    protected function write(array $fields, string $key): Expense
    {
        return $this->expenses->record($fields, $key);
    }

    protected function page(ExpenseForm $form, Problems $problems, int $code = 200): Response
    {
        $chart = ExpenseChoices::chart();

        return response()->view('expenses.form', [
            'words' => FormWords::for(Expense::KIND_EXPENSE),
            'billsStart' => $this->payables->startDate(),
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
            'refundable' => null,
            'openBills' => $this->openBillsOf($form),
        ], $code);
    }

    /** The notice that the vendor chosen has open bills on the form's date (mockups/books-0.11, BM310), or null. @return array{title: string, words: HtmlString}|null */
    private function openBillsOf(ExpenseForm $form): ?array
    {
        $vendor = ctype_digit($form->vendor) && Dates::isDate($form->date) ? Contact::query()->find((int) $form->vendor) : null;
        $open = $vendor === null ? null : app(OpenBillNotices::class)->of($vendor, $form->date);

        return $open === null ? null : OpenBillWords::ofAnExpense($open);
    }

    /** @return array{label: string, id: int, void_date: string, entry: LedgerEntry, note: string, receipts: list<Receipt>}|null the void expense a copy corrects */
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
            'receipts' => array_values(Receipts::of($expense)->all()),
        ];
    }
}
