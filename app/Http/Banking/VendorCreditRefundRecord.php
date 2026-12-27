<?php

namespace App\Http\Banking;

use App\Bills\BillSettlements;
use App\Bills\OpenBillNotices;
use App\Bills\PayablesSettings;
use App\Bills\VendorCreditRefunds;
use App\Http\Bills\CreditRefundForm;
use App\Http\Bills\SettlementQuestion;
use App\Http\Bills\SettlementWords;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseWords;
use App\Ledger\Dates;
use Illuminate\Http\Request;

/**
 * What a vendor paid back of a credit, from a bank line of money in: the
 * refund page's own form (App\Http\Bills\CreditRefundForm), which the oldest
 * credits are drawn on first. It opens on the vendor asked for, or on the one
 * the bank's words name when it holds a credit.
 */
final class VendorCreditRefundRecord extends RecordForm
{
    private CreditRefundForm $form;

    protected function fill(array $fields): void
    {
        $date = (string) $fields['refund_date'];
        $vendor = $fields['contact_id'] ?? null;

        if ($vendor === null) {
            $named = app(OpenBillNotices::class)->named([(string) $this->line->description])[0];
            $vendor = $named !== null && self::held($named->id, $date) !== [] ? $named->id : null;
        }

        $this->form = $this->sent([
            'vendor' => (string) $vendor, 'date' => $date, 'method' => (string) ($fields['method'] ?? ''), 'reference' => (string) ($fields['reference'] ?? ''), 'memo' => (string) $fields['memo'],
        ])->drawn(app(VendorCreditRefunds::class));
    }

    protected function typed(Request $request): void
    {
        $form = $this->sent($request->all());
        // Drawn from what the question showed, once it was asked.
        $this->form = $request->input('step') === 'confirm' ? $form : $form->drawn(app(VendorCreditRefunds::class));
    }

    /** @param  array<array-key, mixed>  $input  as sent; the bank's account and amount are put in it */
    private function sent(array $input): CreditRefundForm
    {
        return CreditRefundForm::fromRequest(new Request(['amount' => $this->amountTyped(), 'account' => (string) $this->account->id, 'key' => str_repeat('0', 32)] + $input), Dates::plain($this->line->line_date));
    }

    /** @return list<array<string, mixed>> what is held with a vendor on a date, as BillSettlements::held() gives it */
    private static function held(?int $vendor, string $date): array
    {
        return $vendor === null || ! Dates::isDate($date) ? [] : app(BillSettlements::class)->held($vendor, $date);
    }

    private function credit(): int
    {
        return array_sum(array_column(self::held($this->form->contact()?->id, $this->form->date), 'left'));
    }

    public function fields(Problems $problems): array
    {
        return $this->form->fields($problems);
    }

    public function refused(array $refusals, Problems $problems, ?string $closedThrough): void
    {
        SettlementWords::refundRefused($this->aboutTheLine($refusals, $problems), $this->form, $this->credit(), $problems, $closedThrough);
    }

    public function hidden(): array
    {
        return $this->carried() + array_diff_key($this->form->hidden(), ['key' => true, 'account' => true, 'amount' => true]);
    }

    public function data(): array
    {
        $contact = $this->form->contact();

        return [
            'form' => $this->form,
            'startDate' => app(PayablesSettings::class)->startDate(),
            'contact' => $contact,
            'held' => self::held($contact?->id, $this->form->date),
            'credit' => $contact === null || ! Dates::isDate($this->form->date) ? null : $this->credit(),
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
        return [SettlementQuestion::paysBack($this->form)];
    }

    public function date(): string
    {
        return $this->form->date;
    }

    public function dateField(): string
    {
        return 'f-date';
    }
}
