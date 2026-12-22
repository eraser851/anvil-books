<?php

namespace App\Http\Expenses;

use Anvil\Core\AmountException;
use Anvil\Core\AmountParser;
use App\Expenses\ExpenseForms;
use App\Expenses\Vendors;
use App\Http\Books\Problems;
use App\Http\Sales\Settling;
use App\Invoicing\RequestKeys;
use App\Models\Contact;
use Illuminate\Http\Request;

/**
 * New expense's form as typed (mockups/books-0.8, BM132 to BM143 and BM158):
 * the date, the account it is paid from, the vendor, the method, the
 * reference, the amount, the memo and the lines (account, amount, memo), as
 * text, so a refused form is drawn again with exactly what was typed. The
 * lines are read from "lines[n][field]" (n from 1).
 *
 * Choosing a vendor fills line 1 with the vendor's default account
 * (withDefaultAccount()), here and never in the browser: the form comes back
 * with the vendor it was drawn with ("vendor_shown") and the account it filled
 * ("filled"), so an account the person chose is never replaced.
 *
 * A line with nothing typed in it is left out; rowOfLine() says which row each
 * line the service names was typed in. A line's memo is one line of text: a
 * break typed in its box is a space.
 */
final class ExpenseForm
{
    /** The most lines read from a form: more than an expense may have, so the service says when there are too many. */
    public const MOST_ROWS = 200;

    /** @param list<array{account: string, amount: string, memo: string}> $rows */
    public function __construct(
        public readonly string $date,
        public readonly string $money,
        public readonly string $vendor,
        public readonly string $vendorShown,
        public readonly string $filled,
        public readonly string $method,
        public readonly string $reference,
        public readonly string $amount,
        public readonly string $memo,
        public readonly array $rows,
        public readonly ?int $copiedFrom,
        public readonly string $key,
    ) {}

    /** A new expense's form: its date, one empty line, and the vendor it was opened for. */
    public static function blank(string $date, string $vendor = ''): self
    {
        return new self($date, '', $vendor, '', '', '', '', '', '', [self::emptyRow()], null, RequestKeys::make());
    }

    /**
     * The form "Void and copy" gives (ExpenseVoids::copyForm()): the voided expense as it was.
     *
     * @param  array<string, mixed>  $form
     */
    public static function fromCopy(array $form): self
    {
        $vendor = (string) $form['contact_id'];

        return new self(
            $form['expense_date'], (string) $form['account_id'], $vendor, $vendor, '', (string) $form['method'], (string) $form['reference'],
            Settling::typed($form['amount_minor']), (string) $form['memo'],
            array_map(static fn (array $line): array => ['account' => (string) $line['account_id'], 'amount' => Settling::typed($line['amount_minor']), 'memo' => (string) $line['memo']], $form['lines']),
            $form['copied_from_expense_id'], RequestKeys::make(),
        );
    }

    public static function fromRequest(Request $request): self
    {
        $text = static fn (mixed $value): string => is_string($value) ? trim($value) : '';
        $rows = [];
        $given = $request->input('lines');

        if (is_array($given)) {
            ksort($given);

            foreach (array_slice($given, 0, self::MOST_ROWS, true) as $row) {
                $row = is_array($row) ? $row : [];
                $rows[] = [
                    'account' => $text($row['account'] ?? ''),
                    'amount' => $text($row['amount'] ?? ''),
                    'memo' => (string) preg_replace('/\s*\R\s*/u', ' ', $text($row['memo'] ?? '')),
                ];
            }
        }

        $copied = $text($request->input('copied_from'));
        $key = $text($request->input('key'));

        return new self(
            $text($request->input('date')),
            $text($request->input('account')),
            $text($request->input('vendor')),
            $text($request->input('vendor_shown')),
            $text($request->input('filled')),
            $text($request->input('method')),
            $text($request->input('reference')),
            $text($request->input('amount')),
            $text($request->input('memo')),
            $rows === [] ? [self::emptyRow()] : $rows,
            ctype_digit($copied) ? (int) $copied : null,
            preg_match('/\A[0-9a-f]{32}\z/', $key) === 1 ? $key : RequestKeys::make(),
        );
    }

    /** The same form with one more empty line. */
    public function withRow(): self
    {
        return $this->with([...$this->rows, self::emptyRow()]);
    }

    /** The same form without line $number (from 1); a form always has one. */
    public function withoutRow(int $number): self
    {
        $rows = $this->rows;
        unset($rows[$number - 1]);

        return $this->with($rows === [] ? [self::emptyRow()] : array_values($rows));
    }

    /** Whether the form may take one more line. */
    public function takesARow(): bool
    {
        return count($this->rows) < ExpenseForms::LINES_LIMIT;
    }

    /**
     * The same form with line 1 on the vendor's default account, when the vendor was just chosen and has one, and line
     * 1 has no account yet or still the one filled for the vendor before. A line 1 left empty beside others stays empty.
     */
    public function withDefaultAccount(Vendors $vendors): self
    {
        if ($this->vendor === $this->vendorShown) {
            return $this;
        }

        $first = $this->rows[0];
        $free = $first['account'] === '' || $first['account'] === $this->filled;
        $leftEmpty = self::isEmpty($first) && $this->rowOfLine() !== [];
        $contact = ctype_digit($this->vendor) && $free && ! $leftEmpty ? Contact::query()->find((int) $this->vendor) : null;
        $account = $contact === null ? null : $vendors->startingAccount($contact);

        if ($account === null) {
            return $this->with($this->rows, $this->filled);
        }

        return $this->with([['account' => (string) $account->id] + $first, ...array_slice($this->rows, 1)], (string) $account->id);
    }

    /** @return list<int> the accounts the lines name */
    public function accountIds(): array
    {
        return array_values(array_map('intval', array_filter(array_column($this->rows, 'account'), 'ctype_digit')));
    }

    /**
     * The fields as Expenses::record() takes them. An amount that can't be read is a problem on its field, and null.
     *
     * @return array<string, mixed>
     */
    public function fields(Problems $problems): array
    {
        $lines = [];

        foreach ($this->rowOfLine() as $row) {
            $typed = $this->rows[$row - 1];
            $lines[] = [
                'account_id' => ctype_digit($typed['account']) ? (int) $typed['account'] : null,
                'amount_minor' => Settling::amount($typed['amount'], $problems, "l{$row}-amount", "line {$row}'s amount", $row),
                'memo' => $typed['memo'],
            ];
        }

        return [
            'expense_date' => $this->date,
            'contact_id' => $this->vendor,
            'account_id' => $this->money,
            'amount_minor' => Settling::amount($this->amount, $problems, 'x-amount', 'the amount'),
            'method' => $this->method,
            'reference' => $this->reference,
            'memo' => $this->memo,
            'lines' => $lines,
            'copied_from_expense_id' => $this->copiedFrom,
        ];
    }

    /**
     * The row each line (from 1) was typed in, the empty rows left out.
     *
     * @return array<int, int> line => row (both from 1)
     */
    public function rowOfLine(): array
    {
        $map = [];
        $line = 0;

        foreach ($this->rows as $index => $row) {
            if (! self::isEmpty($row)) {
                $map[++$line] = $index + 1;
            }
        }

        return $map;
    }

    /**
     * How much of the payment the lines place: the payment (null when none can be read), the lines' total, what is left
     * (null with no payment), and whether a line's amount can't be read.
     *
     * @return array{payment: int|null, lines: int, left: int|null, unread: bool}
     */
    public function placed(): array
    {
        $payment = self::read($this->amount);
        $amounts = array_map(self::read(...), array_values(array_filter(array_column($this->rows, 'amount'), static fn (string $typed): bool => $typed !== '')));
        $lines = array_sum(array_filter($amounts, static fn (?int $amount): bool => $amount !== null));

        return ['payment' => $payment, 'lines' => $lines, 'left' => $payment === null ? null : $payment - $lines, 'unread' => in_array(null, $amounts, true)];
    }

    /** @return array<string, string> the whole form as hidden fields, for the question asked before it is recorded */
    public function hidden(): array
    {
        $hidden = [
            'key' => $this->key, 'date' => $this->date, 'account' => $this->money, 'vendor' => $this->vendor, 'vendor_shown' => $this->vendorShown, 'filled' => $this->filled,
            'method' => $this->method, 'reference' => $this->reference, 'amount' => $this->amount, 'memo' => $this->memo,
        ];

        if ($this->copiedFrom !== null) {
            $hidden['copied_from'] = (string) $this->copiedFrom;
        }

        foreach ($this->rows as $index => $row) {
            foreach ($row as $field => $value) {
                $hidden['lines['.($index + 1)."][{$field}]"] = $value;
            }
        }

        return $hidden;
    }

    /** @param list<array{account: string, amount: string, memo: string}> $rows */
    private function with(array $rows, ?string $filled = null): self
    {
        // Once the vendor has been looked at ($filled is given), it is the one shown.
        return new self($this->date, $this->money, $this->vendor, $filled === null ? $this->vendorShown : $this->vendor, $filled ?? $this->filled, $this->method, $this->reference, $this->amount, $this->memo, $rows, $this->copiedFrom, $this->key);
    }

    private static function read(string $typed): ?int
    {
        try {
            return $typed === '' ? null : AmountParser::parse($typed)->minor();
        } catch (AmountException) {
            return null;
        }
    }

    /** @param array{account: string, amount: string, memo: string} $row */
    private static function isEmpty(array $row): bool
    {
        return $row['account'] === '' && $row['amount'] === '' && $row['memo'] === '';
    }

    /** @return array{account: string, amount: string, memo: string} */
    private static function emptyRow(): array
    {
        return ['account' => '', 'amount' => '', 'memo' => ''];
    }
}
