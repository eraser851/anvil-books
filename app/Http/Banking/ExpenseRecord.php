<?php

namespace App\Http\Banking;

use App\Expenses\SalesTaxPayments;
use App\Expenses\Vendors;
use App\Http\Books\Problems;
use App\Http\Controllers\Expenses\TaxPaymentsController;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseForm;
use App\Http\Expenses\ExpenseQuestion;
use App\Http\Expenses\ExpenseWords;
use App\Http\Expenses\FormWords;
use App\Http\Sales\Settling;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Ledger\Reasons;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\LedgerAccount;
use Illuminate\Http\Request;

/** An expense, a vendor's refund or a sales tax payment from a bank line: the expense pages' own form, its account and amount the line's. */
final class ExpenseRecord extends RecordForm
{
    private ExpenseForm $form;

    protected function fill(array $fields): void
    {
        $tax = $this->kind->value === Expense::KIND_SALES_TAX_PAYMENT;
        $vendor = (string) ($fields['contact_id'] ?? '');
        $rows = array_map(static fn (array $line): array => ['account' => (string) $line['account_id'], 'amount' => Settling::typed((int) $line['amount_minor']), 'memo' => (string) $line['memo']], $fields['lines'] ?? []);

        if ($tax && $vendor === '') {
            $vendor = TaxPaymentsController::lastAgency();
        }

        [$from, $to] = TaxPaymentsController::lastQuarter(Dates::plain($this->line->line_date));

        $this->form = $this->fixed(
            (string) $fields[$this->kind->dateField()], $vendor, $vendor, '', (string) ($fields['method'] ?? ''), (string) ($fields['reference'] ?? ''), (string) $fields['memo'],
            // One line for the whole amount, as most are; a tax payment's own lines are what is not the tax collected.
            $rows === [] ? [['account' => '', 'amount' => $tax ? '' : $this->amountTyped(), 'memo' => '']] : $rows,
            match ($this->kind->value) {
                Expense::KIND_VENDOR_REFUND => ['refunds' => ''],
                Expense::KIND_SALES_TAX_PAYMENT => ['tax_from' => $from, 'tax_to' => $to, 'tax_paid_over' => $this->amountTyped()],
                default => [],
            },
        );
    }

    protected function typed(Request $request): void
    {
        $sent = ExpenseForm::fromRequest($request, $this->kind->value);
        $this->form = $this->fixed($sent->date, $sent->vendor, $sent->vendorShown, $sent->filled, $sent->method, $sent->reference, $sent->memo, $sent->rows, $sent->more);
    }

    /**
     * The form with the bank's account and amount in it, whatever was sent.
     *
     * @param  list<array{account: string, amount: string, memo: string}>  $rows
     * @param  array<string, string>  $more
     */
    private function fixed(string $date, string $vendor, string $shown, string $filled, string $method, string $reference, string $memo, array $rows, array $more): ExpenseForm
    {
        return new ExpenseForm($date, (string) $this->account->id, $vendor, $shown, $filled, $method, $reference, $this->amountTyped(), $memo, $rows, null, str_repeat('0', 32), $this->kind->value, $more);
    }

    public function pressed(Request $request, Problems $problems): void
    {
        $remove = $request->input('remove');

        if (is_string($remove) && ctype_digit($remove)) {
            $this->form = $this->form->withoutRow((int) $remove);
        } elseif ($request->input('action') === 'add') {
            $this->form->takesARow() ? $this->form = $this->form->withRow() : $problems->add(Reasons::sentence(Reasons::TOO_MANY_LINES));
        } elseif ($this->kind->value === Expense::KIND_EXPENSE) {
            $this->form = $this->form->withDefaultAccount(app(Vendors::class));
        }
    }

    public function fields(Problems $problems): array
    {
        // The amount is the line's; a tax payment's is what its parts come to, which BankRecordings holds against it.
        return array_diff_key($this->form->fields($problems), ['copied_from_expense_id' => true, 'keep_receipts' => true]);
    }

    public function refused(array $refusals, Problems $problems, ?string $closedThrough): void
    {
        ExpenseWords::refused($this->aboutTheLine($refusals, $problems), $this->form, $problems, ExpenseChoices::chart(), $closedThrough);
    }

    public function hidden(): array
    {
        return $this->carried() + array_diff_key($this->form->hidden(), ['key' => true, 'account' => true, 'amount' => true]);
    }

    public function data(): array
    {
        $chart = ExpenseChoices::chart();
        $payable = $this->kind->value === Expense::KIND_SALES_TAX_PAYMENT ? SalesTaxPayments::payable() : null;

        return [
            'form' => $this->form, 'chart' => $chart,
            'lineAccounts' => ExpenseChoices::lineAccounts($chart),
            'vendors' => ExpenseChoices::vendors($this->form->vendor),
            'methods' => ExpenseChoices::methods(),
            'words' => FormWords::for($this->kind->value),
            'placed' => $this->form->placed(),
            'refundable' => $this->kind->value === Expense::KIND_VENDOR_REFUND ? ExpenseChoices::refundable($this->form->vendor, $this->form->more['refunds'], $this->form->date) : null,
            'totals' => $this->kind->value === Expense::KIND_SALES_TAX_PAYMENT ? $this->form->taxTotals() : null,
            'payable' => $payable,
            'holds' => $payable !== null && Dates::isDate($this->form->date) ? SalesTaxPayments::holds($payable, $this->form->date) : null,
        ];
    }

    public function facts(): array
    {
        $vendor = $this->vendor();
        ['tax_from' => $from, 'tax_to' => $to] = $this->form->more + ['tax_from' => '', 'tax_to' => ''];

        return array_values(array_filter([
            [$this->kind->value === Expense::KIND_SALES_TAX_PAYMENT ? 'Tax agency' : 'Vendor', $vendor->name ?? 'No vendor', null],
            self::fact('Method', $this->form->method === '' ? '' : ExpenseWords::method($this->form->method, null)),
            self::fact('Reference', $this->form->reference),
            self::fact('Covers', Dates::isDate($from) && Dates::isDate($to) ? Dates::words($from).' to '.Dates::words($to) : ''),
            self::fact('Memo', $this->form->memo),
        ]));
    }

    public function about(array $lines): array
    {
        $chart = ExpenseChoices::chart();

        return ExpenseQuestion::about($this->form, array_map(static fn (LineInput $line): LedgerAccount => $chart[$line->account], array_slice($lines, 1)), $this->vendor());
    }

    public function date(): string
    {
        return $this->form->date;
    }

    private function vendor(): ?Contact
    {
        return ctype_digit($this->form->vendor) ? Contact::query()->find((int) $this->form->vendor) : null;
    }
}
