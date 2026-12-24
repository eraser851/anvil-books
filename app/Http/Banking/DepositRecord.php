<?php

namespace App\Http\Banking;

use App\Banking\UndepositedFunds;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseForm;
use App\Http\Expenses\ExpenseWords;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use Illuminate\Http\Request;

/**
 * A deposit from a bank line: payments that waited in undeposited funds, paid
 * in together, and other money that came in with them, or alone. Its other
 * lines are typed as an expense's are, so App\Http\Expenses\ExpenseForm keeps
 * them. The deposits' own pages are part C of the screens; this is only what
 * recording one from a line needs.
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
        $given = $request->input('payments');
        $this->form = $this->lines($sent->date, $sent->memo, $sent->rows);
        $this->payments = array_values(array_unique(array_map(static fn (mixed $id): int => is_string($id) && preg_match('/\A\d{1,18}\z/', $id) === 1 ? (int) $id : 0, is_array($given) ? array_values($given) : [])));
    }

    /** @param  list<array{account: string, amount: string, memo: string}>  $rows */
    private function lines(string $date, string $memo, array $rows): ExpenseForm
    {
        return new ExpenseForm($date, '', '', '', '', '', '', $this->amountTyped(), $memo, $rows, null, str_repeat('0', 32));
    }

    public function pressed(Request $request, Problems $problems): void
    {
        $remove = $request->input('remove');

        if (is_string($remove) && ctype_digit($remove)) {
            $this->form = $this->form->withoutRow((int) $remove);
        } elseif ($request->input('action') === 'add') {
            $this->form->takesARow() ? $this->form = $this->form->withRow() : $problems->add(Reasons::sentence(Reasons::TOO_MANY_LINES));
        }
    }

    public function fields(Problems $problems): array
    {
        return ['deposit_date' => $this->form->date, 'payments' => $this->payments, 'lines' => $this->form->fields($problems)['lines'], 'memo' => $this->form->memo];
    }

    public function refused(array $refusals, Problems $problems, ?string $closedThrough): void
    {
        $refusals = $this->aboutTheLine($refusals, $problems);
        $ofALine = static fn (Refusal $refusal): bool => $refusal->line !== null && $refusal->reason !== Reasons::PAYABLES_NEEDS_VENDOR;

        foreach ($refusals as $refusal) {
            if (! $ofALine($refusal)) {
                $problems->add($refusal->sentence, match ($refusal->reason) {
                    Reasons::DATE_INVALID, Reasons::DATE_IN_CLOSED_BOOKS, Reasons::BEFORE_BOOKS_START, Reasons::DEPOSIT_BEFORE_PAYMENT, Reasons::DEPOSIT_BEFORE_DEPOSIT_VOID => 'x-date',
                    Reasons::TOO_LONG => 'x-memo',
                    Reasons::PAYABLES_NEEDS_VENDOR => 'l'.($this->form->rowOfLine()[$refusal->line] ?? 1).'-account',
                    default => null,
                });
            }
        }

        ExpenseWords::refused(array_values(array_filter($refusals, $ofALine)), $this->form, $problems, ExpenseChoices::chart(), $closedThrough);
    }

    public function hidden(): array
    {
        $hidden = $this->carried() + ['date' => $this->form->date, 'memo' => $this->form->memo];

        foreach ($this->payments as $index => $id) {
            $hidden["payments[{$index}]"] = (string) $id;
        }

        return $hidden + array_filter($this->form->hidden(), static fn (string $name): bool => str_starts_with($name, 'lines['), ARRAY_FILTER_USE_KEY);
    }

    public function data(): array
    {
        $chart = ExpenseChoices::chart();
        $funds = app(UndepositedFunds::class);
        $waiting = $funds->waiting();
        $ticked = array_sum(array_map(fn (array $row): int => in_array($row['payment']->id, $this->payments, true) ? $row['payment']->amount_minor : 0, $waiting));

        return [
            'form' => $this->form, 'chart' => $chart, 'lineAccounts' => ExpenseChoices::lineAccounts($chart),
            'waiting' => $waiting, 'payments' => $this->payments, 'funds' => $funds->account(),
            'totals' => ['payments' => $ticked, 'other' => $this->form->placed()['lines'], 'total' => $ticked + $this->form->placed()['lines']],
        ];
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
