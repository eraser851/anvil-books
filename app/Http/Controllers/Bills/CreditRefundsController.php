<?php

namespace App\Http\Controllers\Bills;

use Anvil\Core\Clock;
use App\Bills\BillSettlements;
use App\Bills\PayablesSettings;
use App\Bills\VendorCreditRefunds;
use App\Http\Bills\BillPages;
use App\Http\Bills\CreditRefundForm;
use App\Http\Bills\Sent;
use App\Http\Bills\SettlementQuestion;
use App\Http\Bills\SettlementWords;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\VendorCredit;
use App\Models\VendorCreditRefund;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "Record a credit refunded": what a vendor paid back of a credit
 * (mockups/books-0.11, BM301), with its one question, and a refund's own page
 * (BM302). Its rules, and which credits it is drawn from, are
 * App\Bills\VendorCreditRefunds'.
 */
class CreditRefundsController extends Controller
{
    public function __construct(
        private readonly VendorCreditRefunds $refunds,
        private readonly BillSettlements $settlements,
        private readonly PayablesSettings $settings,
        private readonly Lock $lock,
    ) {}

    /** The form for a vendor (?vendor=): all that is held with it. */
    public function create(Request $request): Response
    {
        $id = is_string($request->query('vendor')) ? Sent::id($request->query('vendor')) : null;
        $vendor = $id === null ? null : Contact::query()->find($id);
        $accounts = ExpenseChoices::moneyAccounts(ExpenseChoices::chart());
        $today = Clock::date();

        return $this->page(CreditRefundForm::blank($today, (string) ($accounts[0]['options'][0][0] ?? ''), $vendor, $this->heldBy($vendor, $today)), new Problems);
    }

    public function show(VendorCreditRefund $refund, BillPages $pages): Response
    {
        return $pages->refund($refund);
    }

    /** The form, sent: drawn again for its vendor and date, the question before it is recorded, back from the question, or recorded. */
    public function store(Request $request): Response|RedirectResponse
    {
        $form = CreditRefundForm::fromRequest($request, Clock::date());

        if ($request->input('step') === 'confirm') {
            // Drawn from what the question showed.
            return $this->record($form);
        }

        return $request->input('action') === 'record' ? $this->ask($form->drawn($this->refunds)) : $this->page($form, new Problems);
    }

    private function ask(CreditRefundForm $form): Response
    {
        $problems = new Problems;
        $asked = $this->refunds->preview($form->fields($problems));

        return $problems->any() || $asked['refusals'] !== [] ? $this->refused($form, $asked['refusals'], $problems) : SettlementQuestion::refund($form, $asked['lines']);
    }

    private function record(CreditRefundForm $form): Response|RedirectResponse
    {
        $problems = new Problems;
        $fields = $form->fields($problems);

        if ($problems->any()) {
            return $this->refused($form, $this->refunds->preview($fields)['refusals'], $problems);
        }

        try {
            $refund = $this->refunds->record($fields, $form->key);
        } catch (Refused $refused) {
            return $this->refused($form, $refused->refusals(), $problems);
        }

        return redirect()->route('expenses.bills.refunds.show', $refund)->with('news', [
            'done' => "{$refund->label()} was recorded", 'entry' => $refund->entry->number, 'entry_id' => $refund->entry_id, 'again' => ! $refund->wasRecentlyCreated,
        ]);
    }

    /** @param list<Refusal> $refusals */
    private function refused(CreditRefundForm $form, array $refusals, Problems $problems): Response
    {
        SettlementWords::refundRefused($refusals, $form, $this->heldBy($form->contact(), $form->date), $problems, $this->lock->closedThrough());

        return $this->page($form, $problems, 422);
    }

    private function heldBy(?Contact $vendor, string $date): int
    {
        return array_sum(array_column($this->held($vendor, $date), 'left'));
    }

    /** @return list<array{source: BillPayment|VendorCredit, left: int}> */
    private function held(?Contact $vendor, string $date): array
    {
        return $vendor === null || ! Dates::isDate($date) ? [] : $this->settlements->held($vendor->id, $date);
    }

    private function page(CreditRefundForm $form, Problems $problems, int $code = 200): Response
    {
        $vendor = $form->contact();

        return response()->view('expenses.bills.refunds.form', [
            'form' => $form,
            'problems' => $problems,
            'contact' => $vendor,
            'held' => $this->held($vendor, $form->date),
            'credit' => $this->heldBy($vendor, $form->date),
            'accounts' => ExpenseChoices::moneyAccounts(ExpenseChoices::chart()),
            'vendors' => ExpenseChoices::vendors($form->vendor),
            'startDate' => $this->settings->startDate(),
            'closedThrough' => $this->lock->closedThrough(),
        ], $code);
    }
}
