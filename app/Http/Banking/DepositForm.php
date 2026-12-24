<?php

namespace App\Http\Banking;

use App\Banking\UndepositedFunds;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseChoices;
use App\Http\Expenses\ExpenseForm;
use App\Http\Expenses\ExpenseWords;
use App\Ledger\Dates;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\CustomerPayment;
use Illuminate\Http\Request;

/**
 * A deposit's form as typed (mockups/books-0.9: deposit-form, deposit-fee,
 * deposit-no-payments): the date, the account, a memo, the payments ticked of
 * those that wait in undeposited funds, and other lines typed as an expense's
 * are, so App\Http\Expenses\ExpenseForm keeps them. A deposit recorded from a
 * bank line (DepositRecord) reads its payments and says its refusals the same.
 */
final class DepositForm
{
    /**
     * @param  ExpenseForm  $typed  the date, the account ("money"), the memo, the other lines and the request key
     * @param  list<int>  $payments  the payments ticked
     */
    private function __construct(
        public readonly ExpenseForm $typed,
        public readonly array $payments,
    ) {}

    /**
     * A new deposit's form, dated today, with everything ticked that waited by then: what was paid in is most often all of it.
     *
     * @param  list<array{payment: CustomerPayment, customer: string, days: int}>  $waiting
     */
    public static function blank(string $today, string $account, array $waiting): self
    {
        $ready = array_filter($waiting, static fn (array $row): bool => Dates::plain((string) $row['payment']->payment_date) <= $today);

        return new self(ExpenseForm::blank($today, '', $account), array_values(array_map(static fn (array $row): int => $row['payment']->id, $ready)));
    }

    public static function fromRequest(Request $request): self
    {
        return new self(ExpenseForm::fromRequest($request), self::ticked($request));
    }

    /** @return list<int> the payments ticked; what is not an id is 0, which is no payment */
    public static function ticked(Request $request): array
    {
        $given = $request->input('payments');

        return array_values(array_unique(array_map(static fn (mixed $id): int => is_string($id) && preg_match('/\A\d{1,18}\z/', $id) === 1 ? (int) $id : 0, is_array($given) ? array_values($given) : [])));
    }

    /** The form after one of its own buttons: a line added or taken away. */
    public function pressed(Request $request, Problems $problems): self
    {
        return new self(self::linesPressed($this->typed, $request, $problems), $this->payments);
    }

    /** The lines after "Add a line" or "Remove". */
    public static function linesPressed(ExpenseForm $typed, Request $request, Problems $problems): ExpenseForm
    {
        $remove = $request->input('remove');

        if (is_string($remove) && ctype_digit($remove)) {
            return $typed->withoutRow((int) $remove);
        }

        if ($request->input('action') === 'add') {
            if ($typed->takesARow()) {
                return $typed->withRow();
            }

            $problems->add(Reasons::sentence(Reasons::TOO_MANY_LINES));
        }

        return $typed;
    }

    /** @return array<string, mixed> the fields as Deposits takes them */
    public function fields(Problems $problems): array
    {
        return [
            'deposit_date' => $this->typed->date, 'account_id' => $this->typed->money, 'payments' => $this->payments,
            'lines' => $this->typed->fields($problems)['lines'], 'memo' => $this->typed->memo,
        ];
    }

    /** @param  list<Refusal>  $refusals */
    public function refused(array $refusals, Problems $problems, ?string $closedThrough): void
    {
        self::say($refusals, $this->typed, $problems, $closedThrough, 'd');
    }

    /**
     * A deposit's refusals, each on its field or its line; one about a payment is a sentence of its own.
     *
     * @param  list<Refusal>  $refusals
     * @param  'd'|'x'  $prefix  what the fields' ids begin with
     */
    public static function say(array $refusals, ExpenseForm $typed, Problems $problems, ?string $closedThrough, string $prefix): void
    {
        $ofALine = static fn (Refusal $refusal): bool => $refusal->line !== null && $refusal->reason !== Reasons::PAYABLES_NEEDS_VENDOR;

        foreach ($refusals as $refusal) {
            if (! $ofALine($refusal)) {
                $problems->add($refusal->sentence, match ($refusal->reason) {
                    Reasons::DATE_INVALID, Reasons::DATE_IN_CLOSED_BOOKS, Reasons::BEFORE_BOOKS_START, Reasons::DEPOSIT_BEFORE_PAYMENT, Reasons::DEPOSIT_BEFORE_DEPOSIT_VOID => "{$prefix}-date",
                    Reasons::ACCOUNT_NOT_MONEY => $prefix === 'd' ? 'd-into' : null,
                    Reasons::TOO_LONG => "{$prefix}-memo",
                    Reasons::PAYABLES_NEEDS_VENDOR => 'l'.($typed->rowOfLine()[$refusal->line] ?? 1).'-account',
                    default => null,
                });
            }
        }

        ExpenseWords::refused(array_values(array_filter($refusals, $ofALine)), $typed, $problems, ExpenseChoices::chart(), $closedThrough);
    }

    /** @return array<string, string> the whole form as hidden fields, for its question */
    public function hidden(): array
    {
        return ['key' => $this->typed->key, 'date' => $this->typed->date, 'account' => $this->typed->money, 'memo' => $this->typed->memo] + self::hiddenRows($this->typed, $this->payments);
    }

    /**
     * @param  list<int>  $payments
     * @return array<string, string>
     */
    public static function hiddenRows(ExpenseForm $typed, array $payments): array
    {
        $hidden = [];

        foreach ($payments as $index => $id) {
            $hidden["payments[{$index}]"] = (string) $id;
        }

        return $hidden + array_filter($typed->hidden(), static fn (string $name): bool => str_starts_with($name, 'lines['), ARRAY_FILTER_USE_KEY);
    }

    /**
     * What the form's ticks and lines come to, and the lists it picks from.
     *
     * @param  list<int>  $payments
     * @return array<string, mixed>
     */
    public static function data(ExpenseForm $typed, array $payments): array
    {
        $chart = ExpenseChoices::chart();
        $funds = app(UndepositedFunds::class);
        $waiting = $funds->waiting();
        $ticked = array_sum(array_map(static fn (array $row): int => in_array($row['payment']->id, $payments, true) ? $row['payment']->amount_minor : 0, $waiting));
        $other = $typed->placed()['lines'];

        return [
            'form' => $typed, 'chart' => $chart, 'lineAccounts' => ExpenseChoices::lineAccounts($chart),
            'waiting' => $waiting, 'payments' => $payments, 'funds' => $funds->account(),
            'totals' => ['payments' => $ticked, 'other' => $other, 'total' => $ticked + $other],
        ];
    }

    /**
     * "Payment 15", "Payments 15 and 16", "12 payments": what a deposit holds, by number.
     *
     * @param  list<int>  $payments
     */
    public static function named(array $payments): string
    {
        $last = array_pop($payments);

        return match (true) {
            $last === null => 'No payments',
            $payments === [] => "Payment {$last}",
            count($payments) > 5 => (count($payments) + 1).' payments',
            default => 'Payments '.implode(', ', $payments)." and {$last}",
        };
    }
}
