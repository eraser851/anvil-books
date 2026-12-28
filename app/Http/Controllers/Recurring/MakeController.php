<?php

namespace App\Http\Controllers\Recurring;

use Anvil\Core\Clock;
use App\Bills\BillAccounts;
use App\Bills\OpenBillNotices;
use App\Bills\PayablesSettings;
use App\Expenses\Vendors;
use App\Http\Bills\BillForm;
use App\Http\Bills\BillQuestion;
use App\Http\Bills\BillWords;
use App\Http\Bills\OpenBillWords;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseForm;
use App\Http\Expenses\ExpenseQuestion;
use App\Http\Expenses\ExpenseWords;
use App\Http\Expenses\FormWords;
use App\Http\Expenses\ReceiptUploads;
use App\Http\Recurring\DuePage;
use App\Http\Recurring\ScheduleForm;
use App\Http\Recurring\ScheduleWords;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use App\Models\Schedule;
use App\Models\VendorBill;
use App\Recurring\DueDates;
use App\Recurring\MadeFromSchedule;
use App\Recurring\ScheduleDocuments;
use App\Recurring\ScheduleForms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\HtmlString;

/**
 * "Make it" (mockups/books-0.12: make-bill, make-expense, invoice-draft-made,
 * refused-no-amount, refused-old-window). A bill's and an expense's date opens
 * that document's own form, filled from the schedule, with its one question
 * before it is recorded; an invoice's and a journal entry's makes the draft and
 * goes to it. What is written is App\Recurring\DueDates::make()'s: the same
 * date asked for twice gives the document the first made.
 */
class MakeController extends Controller
{
    public function __construct(
        private readonly DueDates $dates,
        private readonly DuePage $due,
        private readonly Vendors $vendors,
        private readonly Lock $lock,
    ) {}

    public function create(Schedule $schedule, string $date, string $attempt): Response|RedirectResponse
    {
        // A draft is made by the button on the list, which sends a form: opening an address writes nothing.
        if (ScheduleDocuments::isDraft($schedule->kind)) {
            return redirect()->route('recurring');
        }

        $asked = $this->dates->preview($schedule, $date, (int) $attempt);

        if ($asked['form'] === []) {
            return $this->due->refused('Nothing was made.', $asked['refusals'], $schedule, $date, (int) $attempt);
        }

        $form = $asked['form'];
        $typed = ScheduleForm::moneyOut($form + ['date' => $form['bill_date'] ?? $form['expense_date'], 'amount_minor' => $form['total_minor'] ?? null], $form['lines']);

        return $this->page($schedule, $date, (int) $attempt, $schedule->kind === Schedule::KIND_BILL ? BillForm::of($typed)->filled($this->vendors, Clock::date()) : $typed, new Problems);
    }

    public function store(Request $request, Schedule $schedule, string $date, string $attempt): Response|RedirectResponse
    {
        $attempt = (int) $attempt;

        if (ScheduleDocuments::isDraft($schedule->kind)) {
            return $this->draft($schedule, $date, $attempt);
        }

        $form = $this->sent($request, $schedule);
        $typed = $form instanceof BillForm ? $form->typed : $form;
        $with = static fn (ExpenseForm $typed): BillForm|ExpenseForm => $form instanceof BillForm ? $form->with($typed) : $typed;

        if ($request->input('step') === 'confirm') {
            // As it was asked about: nothing more is filled.
            return $this->record($request, $schedule, $date, $attempt, $form);
        }

        // Every other button only draws the form again, so a date that is no longer open is said now.
        $asked = $this->dates->preview($schedule, $date, $attempt);

        if ($asked['form'] === []) {
            return $this->due->refused('Nothing was made.', $asked['refusals'], $schedule, $date, $attempt);
        }

        if (is_string($request->input('remove')) && ctype_digit($request->input('remove'))) {
            return $this->page($schedule, $date, $attempt, $with($typed->withoutRow((int) $request->input('remove'))), new Problems);
        }

        if ($request->input('action') === 'add') {
            if ($typed->takesARow()) {
                return $this->page($schedule, $date, $attempt, $with($typed->withRow()), new Problems);
            }

            return $this->page($schedule, $date, $attempt, $form, (new Problems)->add(Reasons::sentence(Reasons::TOO_MANY_LINES)), 422);
        }

        $form = $with(self::settled($typed));

        return $request->input('action') === 'record' ? $this->ask($schedule, $date, $attempt, $form) : $this->page($schedule, $date, $attempt, $form, new Problems);
    }

    /** An invoice's or a journal entry's draft, made or the one made before, and on to it. */
    private function draft(Schedule $schedule, string $date, int $attempt): Response|RedirectResponse
    {
        try {
            $made = $this->dates->make($schedule, $date, $attempt);
        } catch (Refused $refused) {
            // What the schedule needs repaired is said as the list says it.
            $repairs = DuePage::isOfTheDate($refused->refusals()) ? [] : app(ScheduleForms::class)->toRepair($schedule);

            return $this->due->refused('Nothing was made.', $repairs === [] ? $refused->refusals() : [Refusal::of($refused->reason(), ScheduleWords::toRepair($repairs, $schedule))], $schedule, $date, $attempt);
        }

        $draft = $made->document;
        $redirect = redirect()->route($draft instanceof InvoiceDraft ? 'sales.drafts.edit' : 'journal.edit', $draft->id);
        $done = $draft instanceof InvoiceDraft ? $draft->isIssued() : $draft instanceof JournalDraft && $draft->isPosted();

        // A draft that is a document by now goes on to its page, which has its own words.
        return $draft->wasRecentlyCreated || $done ? $redirect : $redirect->with('status', "This draft was made for {$schedule->name}, ".Dates::words($date).', already. Nothing new was made.');
    }

    /** The question before it is recorded, or the form with everything that is refused. */
    private function ask(Schedule $schedule, string $date, int $attempt, BillForm|ExpenseForm $form, ?Problems $receipts = null): Response
    {
        $problems = new Problems;
        $preview = $this->dates->preview($schedule, $date, $attempt, $form->fields($problems));

        if ($preview['document'] === null) {
            return $this->due->refused('Nothing was made.', $preview['refusals'], $schedule, $date, $attempt);
        }

        if ($problems->any() || $preview['refusals'] !== [] || ($form instanceof BillForm ? $form->typed : $form)->amount === '') {
            return $this->refused($schedule, $date, $attempt, $form, $preview['refusals'], $problems);
        }

        $action = route('recurring.make.store', [$schedule, $date, $attempt]);
        $document = $preview['document'];

        return $form instanceof BillForm
            ? BillQuestion::ask($form, $document['lines'], $document['notices'], $document['due_date'], $receipts, $action)
            : ExpenseQuestion::ask($form, $document['lines'], $document['notices'] ?? [], $action, true, $receipts);
    }

    private function record(Request $request, Schedule $schedule, string $date, int $attempt, BillForm|ExpenseForm $form): Response|RedirectResponse
    {
        $problems = new Problems;
        $fields = $form->fields($problems);

        if ($problems->any()) {
            return $this->ask($schedule, $date, $attempt, $form);
        }

        [$fields['receipts'], $failed] = ReceiptUploads::read($request, 'receipts');

        if ($failed !== []) {
            foreach ($failed as $sentence) {
                $problems->add($sentence, ExpenseQuestion::FILES);
            }

            return $this->ask($schedule, $date, $attempt, $form, $problems);
        }

        try {
            return self::recorded($this->dates->make($schedule, $date, $attempt, $fields));
        } catch (Refused $refused) {
            if (DuePage::isOfTheDate($refused->refusals())) {
                return $this->due->refused('Nothing was made.', $refused->refusals(), $schedule, $date, $attempt);
            }

            $files = array_values(array_filter($refused->refusals(), static fn (Refusal $refusal): bool => isset(ExpenseWords::RECEIPT[$refusal->reason])));

            // Only the files are wrong: the question is asked again, with everything else as it was.
            if (count($files) === count($refused->refusals())) {
                ExpenseWords::receiptsRefused($files, $problems, ExpenseQuestion::FILES);

                return $this->ask($schedule, $date, $attempt, $form, $problems);
            }

            return $this->refused($schedule, $date, $attempt, $form, $refused->refusals(), $problems);
        }
    }

    private static function recorded(MadeFromSchedule $made): RedirectResponse
    {
        /** @var VendorBill|Expense $document */
        $document = $made->document;
        $entry = LedgerEntry::query()->find($document->entry_id, ['id', 'number']);

        return redirect()->route($document instanceof VendorBill ? 'expenses.bills.show' : 'expenses.show', $document)->with('news', [
            'done' => "{$document->label()} was recorded", 'entry' => $entry?->number, 'entry_id' => $entry?->id, 'again' => ! $document->wasRecentlyCreated,
        ]);
    }

    /** The form as sent, with what the server fills in it. A date's document is never a copy of another. */
    private function sent(Request $request, Schedule $schedule): BillForm|ExpenseForm
    {
        $request->request->remove('copied_from');
        $request->request->remove('keep');

        if ($schedule->kind !== Schedule::KIND_BILL) {
            return ExpenseForm::fromRequest($request)->withDefaultAccount($this->vendors);
        }

        $form = BillForm::fromRequest($request);

        return $request->input('step') === 'confirm' ? $form : $form->filled($this->vendors, Clock::date());
    }

    /** One line with no amount yet takes the whole one typed; a whole amount left empty is what the lines come to. */
    private static function settled(ExpenseForm $form): ExpenseForm
    {
        $rows = $form->rows;
        $typed = array_keys($form->rowOfLine()) === [1] ? array_values($form->rowOfLine())[0] - 1 : null;
        $amount = $form->amount;

        if ($typed !== null && $amount !== '' && $rows[$typed]['amount'] === '') {
            $rows[$typed]['amount'] = $amount;
        }

        if ($amount === '' && ! $form->placed()['unread'] && $form->placed()['lines'] !== 0 && array_filter($form->rowOfLine(), static fn (int $row): bool => $rows[$row - 1]['amount'] === '') === []) {
            $amount = Settling::typed($form->placed()['lines']);
        }

        return new ExpenseForm($form->date, $form->money, $form->vendor, $form->vendorShown, $form->filled, $form->method, $form->reference, $amount, $form->memo, $rows, null, $form->key);
    }

    /** @param list<Refusal> $refusals */
    private function refused(Schedule $schedule, string $date, int $attempt, BillForm|ExpenseForm $form, array $refusals, Problems $problems): Response
    {
        $typed = $form instanceof BillForm ? $form->typed : $form;

        if ($typed->amount === '') {
            // No line has its amount either: that is one thing to enter, and it is said once, whether the schedule or the person left it empty.
            $noun = ScheduleWords::noun($schedule->kind);
            $empty = app(ScheduleForms::class)->amount($schedule) === null ? ' The schedule leaves it empty because it changes from time to time.' : '';
            $problems->add("Enter the amount of the {$noun}.{$empty}", $form instanceof BillForm ? 'b-amount' : 'x-amount', "Enter the amount of the {$noun}.");
            $refusals = array_values(array_filter($refusals, static fn (Refusal $refusal): bool => ! in_array($refusal->reason, [Reasons::AMOUNT_INVALID, Reasons::LINES_NOT_EQUAL_AMOUNT, Reasons::AMOUNT_NOT_ABOVE_ZERO], true)));
        }

        $same = $form instanceof BillForm ? $this->sameNumber($schedule, $date, $attempt, $form) : null;
        $form instanceof BillForm
            ? BillWords::refused($refusals, $form, $same, $problems, ExpenseChoices::chart(), $this->lock->closedThrough())
            : ExpenseWords::refused($refusals, $form, $problems, ExpenseChoices::chart(), $this->lock->closedThrough());

        return $this->page($schedule, $date, $attempt, $form, $problems, 422, in_array(Reasons::DUPLICATE_BILL_NUMBER, array_column($refusals, 'reason'), true));
    }

    private function sameNumber(Schedule $schedule, string $date, int $attempt, BillForm $form): ?VendorBill
    {
        return $this->dates->preview($schedule, $date, $attempt, $form->fields(new Problems))['document']['same_number'] ?? null;
    }

    /** The document's own form (BillsController, ExpensesController), sent here and with the schedule it is filled from said on it. */
    private function page(Schedule $schedule, string $date, int $attempt, BillForm|ExpenseForm $form, Problems $problems, int $code = 200, bool $askAboutTheNumber = false): Response
    {
        $chart = ExpenseChoices::chart();
        $startDate = app(PayablesSettings::class)->startDate();
        $shared = [
            'form' => $form,
            'problems' => $problems,
            'chart' => $chart,
            'closedThrough' => $this->lock->closedThrough(),
            'copied' => null,
            'made' => ['schedule' => $schedule, 'date' => $date, 'action' => route('recurring.make.store', [$schedule, $date, $attempt])],
        ];

        if ($form instanceof BillForm) {
            $vendor = $form->vendor();
            $same = $this->sameNumber($schedule, $date, $attempt, $form);

            return response()->view('expenses.bills.form', $shared + [
                'placed' => $form->typed->placed(),
                'lineAccounts' => ExpenseChoices::lineAccounts($chart, BillAccounts::refusals(...)),
                'vendors' => ExpenseChoices::vendors($form->typed->vendor),
                'vendorHelp' => BillWords::vendorHelp($vendor, $vendor === null ? null : $this->vendors->startingBillAccount($vendor)),
                'dueHelp' => BillWords::dueHelp($vendor),
                'same' => $askAboutTheNumber || $form->isAnotherThan($same) ? $same : null,
                'startDate' => $startDate,
            ], $code);
        }

        return response()->view('expenses.form', $shared + [
            'words' => FormWords::for(Expense::KIND_EXPENSE),
            'billsStart' => $startDate,
            'placed' => $form->placed(),
            'moneyAccounts' => ExpenseChoices::moneyAccounts($chart),
            'lineAccounts' => ExpenseChoices::lineAccounts($chart),
            'vendors' => ExpenseChoices::vendors($form->vendor),
            'methods' => ExpenseChoices::methods(),
            'refundable' => null,
            'openBills' => self::openBillsOf($form),
        ], $code);
    }

    /** The notice that the vendor has open bills on the form's date, as on any expense's form. @return array{title: string, words: HtmlString}|null */
    private static function openBillsOf(ExpenseForm $form): ?array
    {
        $vendor = ctype_digit($form->vendor) && Dates::isDate($form->date) ? Contact::query()->find((int) $form->vendor) : null;
        $open = $vendor === null ? null : app(OpenBillNotices::class)->of($vendor, $form->date);

        return $open === null ? null : OpenBillWords::ofAnExpense($open);
    }
}
