<?php

namespace App\Http\Banking;

use App\Bills\BillPayments;
use App\Bills\BillSettlements;
use App\Bills\OpenBillNotices;
use App\Bills\PayablesSettings;
use App\Http\Bills\PaymentForm;
use App\Http\Bills\SettlementQuestion;
use App\Http\Bills\SettlementWords;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseWords;
use App\Ledger\Dates;
use App\Models\VendorBill;
use Illuminate\Http\Request;

/**
 * One vendor's payment and the bills it pays, from a bank line of money out
 * (mockups/books-0.11, BM312): the payment page's own form and its own way of
 * filling the bills, the oldest due first (App\Http\Bills\PaymentForm). It
 * opens on the vendor asked for, or on the one the bank's words name when a
 * bill of its is open (answer 16). No check number is proposed: a check the
 * bank has shown has one.
 */
final class BillPaymentRecord extends RecordForm
{
    private PaymentForm $form;

    protected function fill(array $fields): void
    {
        $date = (string) $fields['payment_date'];
        $vendor = $fields['contact_id'] ?? app(OpenBillNotices::class)->inTheWords((string) $this->line->description, $date)?->contactId;
        $this->form = $this->listed($this->sent([
            'vendor' => (string) $vendor, 'date' => $date, 'method' => (string) ($fields['method'] ?? ''), 'reference' => (string) ($fields['reference'] ?? ''), 'memo' => (string) $fields['memo'],
        ]));
    }

    protected function typed(Request $request): void
    {
        $form = $this->sent($request->all());
        // As it was asked about, nothing more is filled.
        $this->form = $request->input('step') === 'confirm' ? $form : $this->listed($form);
    }

    /**
     * What was sent, with the bank's account and amount in it, and as if both and the method had been shown before: so no check number is filled in.
     *
     * @param  array<array-key, mixed>  $input
     */
    private function sent(array $input): PaymentForm
    {
        $fixed = ['amount' => $this->amountTyped(), 'account' => (string) $this->account->id, 'key' => str_repeat('0', 32)];

        return PaymentForm::fromRequest(new Request($fixed + ['shown_account' => $fixed['account'], 'shown_method' => $input['method'] ?? ''] + $input));
    }

    /** The bills filled, and those of the vendor alone. */
    private function listed(PaymentForm $form): PaymentForm
    {
        $form = $form->filled(app(BillPayments::class), Dates::plain($this->line->line_date));

        return $form->only(array_map(static fn (array $row): int => $row['bill']->id, self::open($form)));
    }

    /** @return list<array{bill: VendorBill, owed: int}> the vendor's open bills on the form's date */
    private static function open(PaymentForm $form): array
    {
        $vendor = $form->contact();

        return $vendor === null || ! Dates::isDate($form->date) ? [] : app(BillSettlements::class)->openBills($vendor->id, $form->date);
    }

    public function fields(Problems $problems): array
    {
        return array_diff_key($this->form->fields($problems), ['copied_from_bill_payment_id' => true]);
    }

    public function refused(array $refusals, Problems $problems, ?string $closedThrough): void
    {
        $listed = array_map(static fn (array $row): int => $row['bill']->id, self::open($this->form));
        SettlementWords::paymentRefused($this->aboutTheLine($refusals, $problems), $this->form, $this->form->billIds(), $listed, $problems, $closedThrough);
    }

    public function hidden(): array
    {
        return $this->carried() + array_diff_key($this->form->hidden(), ['key' => true, 'account' => true, 'amount' => true]);
    }

    public function data(): array
    {
        return [
            'form' => $this->form,
            'startDate' => app(PayablesSettings::class)->startDate(),
            'contact' => $this->form->contact(),
            'open' => self::open($this->form),
            'vendors' => ExpenseChoices::vendors($this->form->vendor),
            'methods' => ExpenseChoices::methods(),
        ];
    }

    public function facts(): array
    {
        return array_values(array_filter([
            ['Vendor', (string) $this->form->contact()?->name, null],
            ['Method', ExpenseWords::method($this->form->method, $this->form->reference), null],
            self::fact('Memo', $this->form->memo),
        ]));
    }

    public function about(array $lines): array
    {
        return [SettlementQuestion::pays($this->form)];
    }

    public function date(): string
    {
        return $this->form->date;
    }

    public function dateField(): string
    {
        return 'p-date';
    }
}
