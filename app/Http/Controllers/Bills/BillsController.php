<?php

namespace App\Http\Controllers\Bills;

use Anvil\Core\Clock;
use App\Bills\BillAccounts;
use App\Bills\BillFilter;
use App\Bills\BillList;
use App\Bills\Bills;
use App\Bills\BillVoids;
use App\Bills\Payables;
use App\Bills\PayablesSettings;
use App\Bills\PaymentsByVendor;
use App\Expenses\Receipts;
use App\Expenses\Vendors;
use App\Http\Bills\BillForm;
use App\Http\Bills\BillPages;
use App\Http\Bills\BillQuestion;
use App\Http\Bills\BillWords;
use App\Http\Books\Figures;
use App\Http\Books\Problems;
use App\Http\Controllers\Books\JournalController;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseQuestion;
use App\Http\Expenses\ExpenseWords;
use App\Http\Expenses\ReceiptUploads;
use App\Http\Sales\ReadingDates;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BillPayment;
use App\Models\DocumentVoid;
use App\Models\LedgerEntry;
use App\Models\Receipt;
use App\Models\VendorBill;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Vendors' bills (the bills plan's sections A and G; mockups/books-0.11): the
 * list (BM272 to BM274, BM314), a new bill with its one question before it is
 * recorded (BM275 to BM279), and a bill's own page (BM280 to BM284, BM315).
 * Every rule and figure is a service's (App\Bills); the page's words for a
 * refusal are App\Http\Bills\BillWords'.
 */
class BillsController extends Controller
{
    /** The statuses the list can be asked for, in the order it offers them. */
    public const STATUSES = [Payables::STATUS_OPEN, Payables::STATUS_PART_PAID, Payables::STATUS_OVERDUE, Payables::STATUS_PAID, Payables::STATUS_VOID];

    /** What the list can be asked for beside a status: Home's bills due soon (App\Bills\BillsHome). */
    public const DUE_SOON = 'due_soon';

    public function __construct(
        private readonly Bills $bills,
        private readonly Vendors $vendors,
        private readonly PayablesSettings $settings,
        private readonly Lock $lock,
    ) {}

    /** The list: every bill unless a status, a vendor or dates are asked for. ?format=csv is every line of them as a CSV (BillList::csv()), and ?format=payments what each payment of the same dates settles (PaymentsByVendor::csv()). Dates that can't be read are said at their fields (422). */
    public function index(Request $request, BillList $list, PaymentsByVendor $payments): Response
    {
        $hasPayments = BillPayment::query()->exists();

        if (! ($hasPayments && $request->query('format') === 'payments') && ! VendorBill::query()->exists()) {
            return response()->view('expenses.bills.empty', ['startDate' => $this->settings->startDate()]);
        }

        $today = Clock::date();
        $problems = new Problems;
        // Neither date need be given: one left out leaves nothing out.
        $from = self::dateAsked($request, 'from', '"Dated from"', 'b-from', $today, $problems);
        $to = self::dateAsked($request, 'to', '"To"', 'b-to', $today, $problems);

        if ($from !== null && $to !== null && $from > $to) {
            $problems->add('"Dated from" is after "To": '.Dates::words($from).' comes after '.Dates::words($to).'. Choose a first date on or before the last.', 'b-from');
        }

        $typed = static fn (string $name): string => (string) ReadingDates::typed($request, $name);
        $vendor = ctype_digit($typed('vendor')) ? (int) $typed('vendor') : null;
        $status = in_array($typed('status'), self::STATUSES, true) ? $typed('status') : null;
        $dueSoon = $typed('status') === self::DUE_SOON;
        $filter = $problems->any() ? null : new BillFilter($from, $to, $vendor, $status, $request->query('void') === '1', $dueSoon);

        if ($filter !== null && $request->query('format') === 'csv') {
            return JournalController::csv($list->csv($filter, $today), "bills-on-{$today}.csv");
        }

        if ($filter !== null && $request->query('format') === 'payments') {
            return JournalController::csv($payments->csv($from, $to, $filter->showVoids), "bill-payments-on-{$today}.csv");
        }

        return response()->view('expenses.bills.index', [
            'hasPayments' => $hasPayments,
            'report' => $filter === null ? null : $list->read($filter, $today, max(1, (int) $request->query('page', '1'))),
            'today' => $today,
            'problems' => $problems,
            'typed' => ['status' => $dueSoon ? self::DUE_SOON : (string) $status, 'vendor' => (string) $vendor, 'from' => $typed('from'), 'to' => $typed('to'), 'void' => $request->query('void') === '1'],
            'vendors' => ExpenseChoices::everyVendor(),
        ], $filter === null ? 422 : 200);
    }

    /** An empty form, one for a vendor (?vendor=), or the copy of a voided bill (?copy=). */
    public function create(Request $request, BillVoids $voids): Response|RedirectResponse
    {
        $copy = $request->query('copy');

        if (is_string($copy) && ctype_digit($copy)) {
            $bill = VendorBill::query()->findOrFail((int) $copy);

            // Only a void bill is copied: while it stands, both would count.
            return $this->copiedFrom($bill->id) === null
                ? redirect()->route('expenses.bills.show', $bill)
                : $this->page(BillForm::fromCopy($voids->copyForm($bill), Receipts::of($bill)->modelKeys()), new Problems);
        }

        $vendor = $request->query('vendor');

        return $this->page(BillForm::blank(Clock::date(), is_string($vendor) && ctype_digit($vendor) ? $vendor : '')->filled($this->vendors, Clock::date()), new Problems);
    }

    public function show(VendorBill $bill, BillPages $pages): Response
    {
        return $pages->bill($bill);
    }

    /**
     * The form, sent: a line added or taken away, its totals worked out, the question before it is recorded, back from
     * the question, or recorded.
     */
    public function store(Request $request): Response|RedirectResponse
    {
        $form = BillForm::fromRequest($request);
        $problems = new Problems;

        if ($request->input('step') === 'confirm') {
            // As it was asked about: nothing more is filled.
            return $this->record($request, $form);
        }

        $form = $form->filled($this->vendors, Clock::date());

        if (is_string($request->input('remove')) && ctype_digit($request->input('remove'))) {
            return $this->page($form->with($form->typed->withoutRow((int) $request->input('remove'))), $problems);
        }

        if ($request->input('action') === 'add') {
            if ($form->typed->takesARow()) {
                return $this->page($form->with($form->typed->withRow()), $problems);
            }

            $problems->add(Reasons::sentence(Reasons::TOO_MANY_LINES));

            return $this->page($form, $problems, 422);
        }

        return $request->input('action') === 'record' ? $this->ask($form) : $this->page($form, $problems);
    }

    /**
     * The question before it is recorded, or the form with everything that is refused.
     *
     * @param  Problems|null  $receipts  why the files chosen with the question were not kept, when it is asked again
     */
    private function ask(BillForm $form, ?Problems $receipts = null): Response
    {
        $problems = new Problems;
        $preview = $this->bills->preview($form->fields($problems));

        return $problems->any() || $preview['refusals'] !== []
            ? $this->refused($form, $preview['refusals'], $problems)
            : BillQuestion::ask($form, $preview['lines'], $preview['notices'], $preview['due_date'], $receipts);
    }

    private function record(Request $request, BillForm $form): Response|RedirectResponse
    {
        $problems = new Problems;
        $fields = $form->fields($problems);

        if ($problems->any()) {
            return $this->ask($form);
        }

        [$fields['receipts'], $failed] = ReceiptUploads::read($request, 'receipts');

        if ($failed !== []) {
            foreach ($failed as $sentence) {
                $problems->add($sentence, ExpenseQuestion::FILES);
            }

            return $this->ask($form, $problems);
        }

        try {
            $bill = $this->bills->record($fields, $form->typed->key);
        } catch (Refused $refused) {
            $files = array_values(array_filter($refused->refusals(), static fn (Refusal $refusal): bool => isset(ExpenseWords::RECEIPT[$refusal->reason])));

            // Only the files are wrong: the question is asked again, with everything else as it was.
            if (count($files) === count($refused->refusals())) {
                ExpenseWords::receiptsRefused($files, $problems, ExpenseQuestion::FILES);

                return $this->ask($form, $problems);
            }

            return $this->refused($form, $refused->refusals(), $problems);
        }

        $entry = LedgerEntry::query()->find($bill->entry_id, ['id', 'number']);

        return redirect()->route('expenses.bills.show', $bill)->with('news', [
            'done' => "{$bill->label()} was recorded", 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $bill->wasRecentlyCreated,
        ]);
    }

    /** @param list<Refusal> $refusals */
    private function refused(BillForm $form, array $refusals, Problems $problems): Response
    {
        BillWords::refused($refusals, $form, $this->bills->preview($form->fields(new Problems))['same_number'], $problems, ExpenseChoices::chart(), $this->lock->closedThrough());

        return $this->page($form, $problems, 422, in_array(Reasons::DUPLICATE_BILL_NUMBER, array_column($refusals, 'reason'), true));
    }

    /** @param bool $askAboutTheNumber whether the form was just refused because another bill has the number */
    private function page(BillForm $form, Problems $problems, int $code = 200, bool $askAboutTheNumber = false): Response
    {
        $chart = ExpenseChoices::chart();
        $vendor = $form->vendor();
        $same = $this->bills->preview($form->fields(new Problems))['same_number'];

        return response()->view('expenses.bills.form', [
            'form' => $form,
            'placed' => $form->typed->placed(),
            'problems' => $problems,
            'chart' => $chart,
            'lineAccounts' => ExpenseChoices::lineAccounts($chart, BillAccounts::refusals(...)),
            'vendors' => ExpenseChoices::vendors($form->typed->vendor),
            'vendorHelp' => BillWords::vendorHelp($vendor, $vendor === null ? null : $this->vendors->startingBillAccount($vendor)),
            'dueHelp' => BillWords::dueHelp($vendor),
            // The tick is offered only after the refusal, and stays while it is ticked for that bill.
            'same' => $askAboutTheNumber || $form->isAnotherThan($same) ? $same : null,
            'startDate' => $this->settings->startDate(),
            'closedThrough' => $this->lock->closedThrough(),
            'copied' => $form->typed->copiedFrom === null ? null : $this->copiedFrom($form->typed->copiedFrom),
        ], $code);
    }

    /** @return array{label: string, id: int, void_date: string, entry: LedgerEntry, note: string, receipts: list<Receipt>}|null the void bill a copy corrects */
    private function copiedFrom(int $id): ?array
    {
        $bill = VendorBill::query()->where('kind', VendorBill::KIND_BILL)->find($id);
        $void = $bill === null ? null : DocumentVoid::query()->with('reversal')->where('document_type', VendorBill::DOCUMENT_TYPE)->where('document_id', $id)->first();

        if ($bill === null || $void === null) {
            return null;
        }

        $was = Dates::plain((string) $bill->bill_date);
        $starts = app(BillVoids::class)->copyForm($bill)['bill_date'];

        return [
            'label' => $bill->label(), 'id' => $bill->id, 'void_date' => Dates::plain((string) $void->void_date), 'entry' => $void->reversal,
            'note' => $starts === $was ? '' : 'Its date, '.Figures::words($was).', is in closed books, so the copy is dated '.Figures::words($starts).'. ',
            'receipts' => array_values(Receipts::of($bill)->all()),
        ];
    }

    /** A date of the list's form, or null when none was given or it can't be read (then said on its field). */
    private static function dateAsked(Request $request, string $name, string $label, string $field, string $today, Problems $problems): ?string
    {
        return ReadingDates::typed($request, $name) === null ? null : ReadingDates::one($request, $name, $today, $label, $field, $problems);
    }
}
