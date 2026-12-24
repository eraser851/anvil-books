<?php

namespace App\Http\Banking;

use App\Banking\UndepositedFunds;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseForm;
use Illuminate\Http\Request;

/**
 * A deposit from a bank line: payments that waited in undeposited funds, paid
 * in together, and other money that came in with them, or alone. Its other
 * lines are typed as an expense's are, so App\Http\Expenses\ExpenseForm keeps
 * them, and DepositForm reads and says what the two deposit forms have in
 * common.
 */
final class DepositRecord extends RecordForm
{
    private ExpenseForm $form;

    /** @var list<int> the payments ticked */
    private array $payments = [];

    protected function fill(array $fields): void
    {
        $alone = app(UndepositedFunds::class)->waiting() === [];
        $this->form = $this->lines((string) $fields['deposit_date'], (string) $fields['memo'], [['account' => '', 'amount' => $alone ? $this->amountTyped() : '', 'memo' => '']]);
    }

    protected function typed(Request $request): void
    {
        $sent = ExpenseForm::fromRequest($request);
        $this->form = $this->lines($sent->date, $sent->memo, $sent->rows);
        $this->payments = DepositForm::ticked($request);
    }

    /** @param  list<array{account: string, amount: string, memo: string}>  $rows */
    private function lines(string $date, string $memo, array $rows): ExpenseForm
    {
        return new ExpenseForm($date, '', '', '', '', '', '', $this->amountTyped(), $memo, $rows, null, str_repeat('0', 32));
    }

    public function pressed(Request $request, Problems $problems): void
    {
        $this->form = DepositForm::linesPressed($this->form, $request, $problems);
    }

    public function fields(Problems $problems): array
    {
        return ['deposit_date' => $this->form->date, 'payments' => $this->payments, 'lines' => $this->form->fields($problems)['lines'], 'memo' => $this->form->memo];
    }

    public function refused(array $refusals, Problems $problems, ?string $closedThrough): void
    {
        DepositForm::say($this->aboutTheLine($refusals, $problems), $this->form, $problems, $closedThrough, 'x');
    }

    public function hidden(): array
    {
        return $this->carried() + ['date' => $this->form->date, 'memo' => $this->form->memo] + DepositForm::hiddenRows($this->form, $this->payments);
    }

    public function data(): array
    {
        return DepositForm::data($this->form, $this->payments);
    }

    public function facts(): array
    {
        return array_values(array_filter([self::fact('Memo', $this->form->memo)]));
    }

    public function about(array $lines): array
    {
        return match (count($this->payments)) {
            0 => ['It holds no payments.'],
            1 => ["It holds Payment {$this->payments[0]}, which no longer waits in undeposited funds."],
            default => ['It holds '.count($this->payments).' payments, which no longer wait in undeposited funds.'],
        };
    }

    public function date(): string
    {
        return $this->form->date;
    }
}
