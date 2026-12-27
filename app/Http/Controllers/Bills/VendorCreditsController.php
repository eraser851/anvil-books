<?php

namespace App\Http\Controllers\Bills;

use Anvil\Core\Clock;
use App\Bills\BillAccounts;
use App\Bills\BillVoids;
use App\Bills\PayablesSettings;
use App\Bills\VendorCredits;
use App\Expenses\Receipts;
use App\Expenses\Vendors;
use App\Http\Bills\BillPages;
use App\Http\Bills\CreditForm;
use App\Http\Bills\Sent;
use App\Http\Bills\SettlementQuestion;
use App\Http\Bills\SettlementWords;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseQuestion;
use App\Http\Expenses\ExpenseWords;
use App\Http\Expenses\ReceiptUploads;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "Record a vendor credit" (mockups/books-0.11, BM296 and BM297), with its one
 * question before it is recorded, and a credit's own page (BM298 and BM299).
 * It works as a bill's form does (BillsController), and its rules and figures
 * are App\Bills\VendorCredits'.
 */
class VendorCreditsController extends Controller
{
    public function __construct(
        private readonly VendorCredits $credits,
        private readonly Vendors $vendors,
        private readonly PayablesSettings $settings,
        private readonly Lock $lock,
    ) {}

    /** An empty form, one for a vendor (?vendor=) or for a bill (?bill=), or the copy of a voided credit (?copy=). */
    public function create(Request $request, BillVoids $voids): Response|RedirectResponse
    {
        $asked = static fn (string $name): ?int => is_string($request->query($name)) ? Sent::id($request->query($name)) : null;
        $today = Clock::date();

        if ($asked('copy') !== null) {
            $credit = VendorCredit::query()->findOrFail($asked('copy'));

            return $credit->isCarriedIn() || BillPages::copied($credit) === null
                ? redirect()->route('expenses.bills.credits.show', $credit)
                : $this->page(CreditForm::fromCopy($voids->copyForm($credit), Receipts::of($credit)->modelKeys()), new Problems);
        }

        $bill = $asked('bill') === null ? null : VendorBill::query()->find($asked('bill'));

        return $this->page($bill === null ? CreditForm::blank($today, (string) $asked('vendor'))->filled($this->vendors, $today) : CreditForm::forBill($today, $bill)->filled($this->vendors, $today), new Problems);
    }

    public function show(VendorCredit $credit, BillPages $pages): Response
    {
        return $pages->credit($credit);
    }

    /**
     * The form, sent: a line added or taken away, its totals worked out, the question before it is recorded, back from
     * the question, or recorded.
     */
    public function store(Request $request): Response|RedirectResponse
    {
        $form = CreditForm::fromRequest($request);
        $problems = new Problems;

        if ($request->input('step') === 'confirm') {
            // As it was asked about: nothing more is filled.
            return $this->record($request, $form);
        }

        $form = $form->filled($this->vendors, Clock::date());

        if (Sent::id(Sent::text($request, 'remove')) !== null) {
            return $this->page($form->with($form->typed->withoutRow((int) Sent::text($request, 'remove'))), $problems);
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

    /** @param Problems|null $receipts why the files chosen with the question were not kept, when it is asked again */
    private function ask(CreditForm $form, ?Problems $receipts = null): Response
    {
        $problems = new Problems;
        $asked = $this->credits->preview($form->fields($problems));

        return $problems->any() || $asked['refusals'] !== []
            ? $this->refused($form, $asked['refusals'], $problems)
            : SettlementQuestion::credit($form, $asked, $receipts);
    }

    private function record(Request $request, CreditForm $form): Response|RedirectResponse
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
            $credit = $this->credits->record($fields, $form->typed->key);
        } catch (Refused $refused) {
            $files = array_values(array_filter($refused->refusals(), static fn (Refusal $refusal): bool => isset(ExpenseWords::RECEIPT[$refusal->reason])));

            // Only the files are wrong: the question is asked again, with everything else as it was.
            if (count($files) === count($refused->refusals())) {
                ExpenseWords::receiptsRefused($files, $problems, ExpenseQuestion::FILES);

                return $this->ask($form, $problems);
            }

            return $this->refused($form, $refused->refusals(), $problems);
        }

        return redirect()->route('expenses.bills.credits.show', $credit)->with('news', [
            'done' => "{$credit->label()} was recorded", 'entry' => $credit->entry?->number, 'entry_id' => $credit->entry_id, 'again' => ! $credit->wasRecentlyCreated,
        ]);
    }

    /** @param list<Refusal> $refusals */
    private function refused(CreditForm $form, array $refusals, Problems $problems): Response
    {
        SettlementWords::creditRefused($refusals, $form, $this->billFor($form), $problems, ExpenseChoices::chart(), $this->lock->closedThrough());

        return $this->page($form, $problems, 422);
    }

    /** @return array{bill: VendorBill, credits: list<VendorCredit>, credited_minor: int, room_minor: int}|null the bill the form names, when a credit may still be for it */
    private function billFor(CreditForm $form): ?array
    {
        $rows = array_filter($this->bills($form), static fn (array $row): bool => (string) $row['bill']->id === $form->bill);

        return array_values($rows)[0] ?? null;
    }

    /** @return list<array{bill: VendorBill, credits: list<VendorCredit>, credited_minor: int, room_minor: int}> */
    private function bills(CreditForm $form): array
    {
        $vendor = $form->vendor();

        return $vendor === null ? [] : $this->credits->billsFor($vendor->id);
    }

    private function page(CreditForm $form, Problems $problems, int $code = 200): Response
    {
        $chart = ExpenseChoices::chart();
        $vendor = $form->vendor();
        $copied = $form->typed->copiedFrom === null ? null : VendorCredit::query()->where('kind', VendorCredit::KIND_VENDOR_CREDIT)->find($form->typed->copiedFrom);

        return response()->view('expenses.bills.credits.form', [
            'form' => $form,
            'placed' => $form->typed->placed(),
            'problems' => $problems,
            'chart' => $chart,
            'lineAccounts' => ExpenseChoices::lineAccounts($chart, BillAccounts::creditRefusals(...)),
            'vendors' => ExpenseChoices::vendors($form->typed->vendor),
            'vendorHelp' => $vendor === null ? 'Choosing one, then Update totals, lists its bills and starts the first line with its default account.' : null,
            'bills' => SettlementQuestion::billOptions($this->bills($form), $form->bill, $vendor),
            'credited' => $this->billFor($form),
            'startDate' => $this->settings->startDate(),
            'closedThrough' => $this->lock->closedThrough(),
            'copied' => $copied === null ? null : BillPages::copied($copied),
        ], $code);
    }
}
