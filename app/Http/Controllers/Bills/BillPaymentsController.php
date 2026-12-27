<?php

namespace App\Http\Controllers\Bills;

use Anvil\Core\Clock;
use App\Bills\BillPayments;
use App\Bills\BillSettlements;
use App\Bills\BillVoids;
use App\Bills\PayablesSettings;
use App\Http\Bills\BillPages;
use App\Http\Bills\PaymentForm;
use App\Http\Bills\Sent;
use App\Http\Bills\SettlementQuestion;
use App\Http\Bills\SettlementWords;
use App\Http\Books\Problems;
use App\Http\Controllers\Controller;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseWords;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\BillPayment;
use App\Models\VendorBill;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "Record a bill payment", to one vendor (mockups/books-0.11, BM289 to BM291),
 * and a payment's own page (BM292 to BM295). The amounts proposed, the check
 * number, every rule and every figure are App\Bills\BillPayments'; the page's
 * words for a refusal are App\Http\Bills\SettlementWords'.
 */
class BillPaymentsController extends Controller
{
    public function __construct(
        private readonly BillPayments $payments,
        private readonly BillSettlements $settlements,
        private readonly PayablesSettings $settings,
        private readonly Lock $lock,
    ) {}

    /** An empty form, one for a vendor (?vendor=) or for what is owed on a bill (?bill=), or the copy of a voided payment (?copy=). */
    public function create(Request $request, BillVoids $voids): Response|RedirectResponse
    {
        $asked = static fn (string $name): ?int => is_string($request->query($name)) ? Sent::id($request->query($name)) : null;
        $today = Clock::date();

        if ($asked('copy') !== null) {
            $payment = BillPayment::query()->findOrFail($asked('copy'));

            if ($this->copiedFrom($payment->id) === null) {
                return redirect()->route('expenses.bills.payments.show', $payment);
            }

            // A bill paid since then is not listed, so nothing is put on it.
            $form = PaymentForm::fromCopy($voids->copyForm($payment));

            return $this->page($form->only($this->listed($form)), new Problems);
        }

        $bill = $asked('bill') === null ? null : VendorBill::query()->find($asked('bill'));
        $accounts = ExpenseChoices::moneyAccounts(ExpenseChoices::chart());

        return $this->page(PaymentForm::blank(
            $today, (string) ($accounts[0]['options'][0][0] ?? ''), (string) $asked('vendor'), $bill, $bill === null ? 0 : $this->settlements->lowestOwedFrom($bill, max($today, Dates::plain((string) $bill->bill_date))),
        )->filled($this->payments, $today), new Problems);
    }

    public function show(BillPayment $payment, BillPages $pages): Response
    {
        return $pages->payment($payment);
    }

    /** The form, sent: drawn again with its sums, the question before it is recorded, back from the question, or recorded. */
    public function store(Request $request): Response|RedirectResponse
    {
        $form = PaymentForm::fromRequest($request);

        if ($request->input('step') === 'confirm') {
            // As it was asked about: nothing more is filled.
            return $this->record($form);
        }

        $form = $form->filled($this->payments, Clock::date());
        $form = $form->only($this->listed($form));

        return $request->input('action') === 'record' ? $this->ask($form) : $this->page($form, new Problems);
    }

    private function ask(PaymentForm $form): Response
    {
        $problems = new Problems;
        $asked = $this->payments->preview($form->fields($problems));

        return $problems->any() || $asked['refusals'] !== [] ? $this->refused($form, $asked['refusals'], $problems) : SettlementQuestion::payment($form, $asked);
    }

    private function record(PaymentForm $form): Response|RedirectResponse
    {
        $problems = new Problems;
        $fields = $form->fields($problems);

        if ($problems->any()) {
            return $this->refused($form, $this->payments->preview($fields)['refusals'], $problems);
        }

        try {
            $payment = $this->payments->record($fields, $form->key);
        } catch (Refused $refused) {
            return $this->refused($form, $refused->refusals(), $problems);
        }

        return redirect()->route('expenses.bills.payments.show', $payment)->with('news', [
            'done' => "{$payment->label()} was recorded", 'entry' => $payment->entry->number, 'entry_id' => $payment->entry_id, 'again' => ! $payment->wasRecentlyCreated,
        ]);
    }

    /** @param list<Refusal> $refusals */
    private function refused(PaymentForm $form, array $refusals, Problems $problems): Response
    {
        $listed = $this->listed($form);
        SettlementWords::paymentRefused($refusals, $form, $form->billIds(), $listed, $problems, $this->lock->closedThrough());

        return $this->page($form->only($listed), $problems, 422);
    }

    /** @return list<array{bill: VendorBill, owed: int}> the vendor's open bills on the form's date */
    private function open(PaymentForm $form): array
    {
        $vendor = $form->contact();

        return $vendor === null || ! Dates::isDate($form->date) ? [] : $this->settlements->openBills($vendor->id, $form->date);
    }

    /** @return list<int> the bills the form lists */
    private function listed(PaymentForm $form): array
    {
        return array_map(static fn (array $row): int => $row['bill']->id, $this->open($form));
    }

    private function page(PaymentForm $form, Problems $problems, int $code = 200): Response
    {
        $chart = ExpenseChoices::chart();
        $account = $chart->get((int) $form->account);
        $next = $form->nextCheck($this->payments);

        return response()->view('expenses.bills.payments.form', [
            'form' => $form,
            'problems' => $problems,
            'contact' => $form->contact(),
            'open' => $this->open($form),
            'accounts' => ExpenseChoices::moneyAccounts($chart),
            'vendors' => ExpenseChoices::vendors($form->vendor),
            'referenceHelp' => match (true) {
                $form->method !== 'check' => null,
                $next === null || $account === null => 'As printed on the check.',
                $form->reference === $next => 'The next after the check dated latest from '.ExpenseWords::account($account).'. It can be changed.',
                default => 'The next after the check dated latest from '.ExpenseWords::account($account)." is {$next}.",
            },
            'startDate' => $this->settings->startDate(),
            'closedThrough' => $this->lock->closedThrough(),
            'copied' => $form->copiedFrom === null ? null : $this->copiedFrom($form->copiedFrom),
        ], $code);
    }

    /** @return array<string, mixed>|null the void payment a copy corrects, as BillPages::copied() tells it */
    private function copiedFrom(int $id): ?array
    {
        $payment = BillPayment::query()->find($id);

        return $payment === null ? null : BillPages::copied($payment);
    }
}
