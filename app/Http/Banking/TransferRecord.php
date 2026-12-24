<?php

namespace App\Http\Banking;

use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseWords;
use App\Http\Expenses\TransferForm;
use App\Ledger\Reasons;
use Illuminate\Http\Request;

/** A transfer from a bank line: one side is the line's account, the other is chosen. */
final class TransferRecord extends RecordForm
{
    private TransferForm $form;

    protected function fill(array $fields): void
    {
        $this->form = $this->fixed((string) $fields['transfer_date'], (string) ($fields[$this->out() ? 'to_account_id' : 'from_account_id'] ?? ''), (string) ($fields['reference'] ?? ''), (string) $fields['memo']);
    }

    protected function typed(Request $request): void
    {
        $this->form = $this->fixed(self::text($request, 'date'), self::text($request, 'other'), self::text($request, 'reference'), self::text($request, 'memo'));
    }

    private function fixed(string $date, string $other, string $reference, string $memo): TransferForm
    {
        $here = (string) $this->account->id;

        return new TransferForm($date, $this->out() ? $here : $other, $this->out() ? $other : $here, $this->amountTyped(), $reference, $memo, str_repeat('0', 32));
    }

    /** Whether the money left the line's account. */
    public function out(): bool
    {
        return $this->line->amount_minor < 0;
    }

    private function other(): string
    {
        return $this->out() ? $this->form->to : $this->form->from;
    }

    public function fields(Problems $problems): array
    {
        return $this->form->fields($problems);
    }

    public function refused(array $refusals, Problems $problems, ?string $closedThrough): void
    {
        $rest = [];

        foreach ($this->aboutTheLine($refusals, $problems) as $refusal) {
            // The one side that can be chosen here is the one to change.
            $refusal->reason === Reasons::TRANSFER_SAME_ACCOUNT ? $problems->add($refusal->sentence, $this->out() ? 't-to' : 't-from') : $rest[] = $refusal;
        }

        ExpenseWords::transferRefused($rest, $this->form, $problems, $closedThrough);
    }

    public function hidden(): array
    {
        return $this->carried() + ['date' => $this->form->date, 'other' => $this->other(), 'reference' => $this->form->reference, 'memo' => $this->form->memo];
    }

    public function data(): array
    {
        $chart = ExpenseChoices::chart();

        return [
            'form' => $this->form, 'chart' => $chart, 'out' => $this->out(), 'other' => $this->other(),
            'moneyAccounts' => ExpenseChoices::moneyAccounts($chart->except([$this->account->id])),
            'otherAccount' => $chart->get((int) $this->other()),
        ];
    }

    public function facts(): array
    {
        return array_values(array_filter([self::fact('Reference', $this->form->reference), self::fact('Memo', $this->form->memo)]));
    }

    public function about(array $lines): array
    {
        $other = ExpenseChoices::chart()->get((int) $this->other());

        return [
            'It is not an expense: profit does not change, and it is not counted as money out.',
            ...($other === null ? [] : ['Only this side is matched now. The other side, on '.BankPages::account($other).', waits for the line in its own file.']),
        ];
    }

    public function date(): string
    {
        return $this->form->date;
    }

    public function dateField(): string
    {
        return 't-date';
    }
}
