<?php

namespace App\Http\Books;

use Anvil\Core\AmountException;
use Anvil\Core\AmountParser;
use Anvil\Core\Money;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use App\Models\JournalDraft;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The journal entry form as typed (mockups/books-0.6, entry-draft): a date, a
 * memo, a date to reverse on (mockups/books-0.12, journal-reverse-on), and rows
 * of account, debit, credit, contact and line memo, numbered from 1 as the page
 * names them (lines[1][account] ...). A line's memo is one line of text: a line
 * break typed in its box becomes a space. It works without
 * JavaScript: "Add a line", "Remove line n" and "Update totals" send the form
 * back and it is drawn again, with nothing saved.
 *
 * It only reads what was typed. The rules are the services' (JournalDrafts,
 * Posting); this class turns the typed amounts into the signed smallest units
 * the drafts keep, and says when a typed amount can't be read.
 */
final class EntryForm
{
    /** The most rows a form takes back: far more than an entry needs, and a bound on what is read. */
    public const MOST_ROWS = 200;

    /**
     * @param  list<array{account: string, debit: string, credit: string, contact: string, memo: string}>  $rows
     * @param  string|null  $reverseOn  "Reverse on"; null when the form that was sent does not ask for it
     */
    public function __construct(
        public readonly string $date,
        public readonly string $memo,
        public readonly array $rows,
        public readonly ?int $version = null,
        public readonly string $key = '',
        public readonly ?string $reverseOn = null,
    ) {}

    /** A new entry: two empty lines, dated as given. */
    public static function blank(string $date = ''): self
    {
        return new self($date, '', [self::emptyRow(), self::emptyRow()], null, (string) Str::uuid());
    }

    public static function fromRequest(Request $request): self
    {
        $rows = [];

        foreach (array_slice((array) $request->input('lines', []), 0, self::MOST_ROWS) as $row) {
            $row = is_array($row) ? $row : [];
            $rows[] = [
                'account' => self::text($row['account'] ?? ''),
                'debit' => self::text($row['debit'] ?? ''),
                'credit' => self::text($row['credit'] ?? ''),
                'contact' => self::text($row['contact'] ?? ''),
                'memo' => (string) preg_replace('/\s*\R\s*/u', ' ', self::text($row['memo'] ?? '')),
            ];
        }

        $version = $request->input('version');
        $key = self::text($request->input('form_key', ''));

        return new self(
            self::text($request->input('date', '')),
            self::text($request->input('memo', '')),
            $rows === [] ? [self::emptyRow(), self::emptyRow()] : $rows,
            is_numeric($version) ? (int) $version : null,
            RequestKeys::postedFormKey($key) ?? (string) Str::uuid(),
            $request->has('reverse_on') ? self::text($request->input('reverse_on')) : null,
        );
    }

    public static function fromDraft(JournalDraft $draft): self
    {
        $rows = [];

        foreach ($draft->lines as $line) {
            $amount = Money::ofMinor((int) ($line->amount_minor ?? 0));
            $rows[] = [
                'account' => $line->account_id === null ? '' : (string) $line->account_id,
                'debit' => $amount->isPositive() ? $amount->plain() : '',
                'credit' => $amount->isNegative() ? $amount->plain() : '',
                'contact' => $line->contact_id === null ? '' : (string) $line->contact_id,
                'memo' => (string) $line->memo,
            ];
        }

        while (count($rows) < 2) {
            $rows[] = self::emptyRow();
        }

        return new self((string) $draft->entry_date, (string) $draft->memo, $rows, $draft->version, '', (string) $draft->reverse_on);
    }

    /** The same form at another version of its draft. */
    public function atVersion(int $version): self
    {
        return new self($this->date, $this->memo, $this->rows, $version, $this->key, $this->reverseOn);
    }

    /** The same form with one more empty row. */
    public function withRow(): self
    {
        return $this->with([...$this->rows, self::emptyRow()]);
    }

    /** The same form without row $number (from 1); never fewer than one row. */
    public function withoutRow(int $number): self
    {
        $rows = $this->rows;
        unset($rows[$number - 1]);
        $rows = array_values($rows);

        return $this->with($rows === [] ? [self::emptyRow()] : $rows);
    }

    /** The rows with something in them, in order: an empty row is not a line. At least two rows are drawn. */
    public function compacted(): self
    {
        return $this->with(array_values(array_filter($this->rows, static fn (array $row): bool => ! self::isEmpty($row))));
    }

    /** The rows to draw: at least two. @return list<array{account: string, debit: string, credit: string, contact: string, memo: string}> */
    public function shownRows(): array
    {
        $rows = $this->rows;

        while (count($rows) < 2) {
            $rows[] = self::emptyRow();
        }

        return $rows;
    }

    /** The account ids the rows name. @return list<int> */
    public function accountIds(): array
    {
        return array_values(array_unique(array_map('intval', array_filter(array_column($this->rows, 'account'), 'ctype_digit'))));
    }

    /** The contact ids the rows name. @return list<int> */
    public function contactIds(): array
    {
        return array_values(array_unique(array_map('intval', array_filter(array_column($this->rows, 'contact'), 'ctype_digit'))));
    }

    /**
     * The lines as JournalDrafts takes them, or null when a typed date or
     * amount can't be read (each problem is added, marked on its field).
     *
     * @return list<array{account_id: int|null, amount_minor: int, contact_id: int|null, memo: string|null}>|null
     */
    public function lines(Problems $problems): ?array
    {
        $lines = [];
        $before = count($problems->summary());

        if ($this->date !== '' && ! Dates::isDate($this->date)) {
            $problems->add('Enter the date as a whole date, such as 2026-04-21.', 'entry-date');
        }

        if ((string) $this->reverseOn !== '' && ! Dates::isDate((string) $this->reverseOn)) {
            $problems->add('Enter the date to reverse on as a whole date, such as 2026-05-01, or leave it empty.', 'entry-reverse');
        }

        foreach ($this->rows as $index => $row) {
            $number = $index + 1;
            $debit = $this->amount($row['debit'], $number, 'debit', $problems);
            $credit = $this->amount($row['credit'], $number, 'credit', $problems);

            if ($debit !== null && $credit !== null && ! $debit->isZero() && ! $credit->isZero()) {
                $problems->add("Line {$number} has a debit and a credit. Give one of them, or split it into two lines.", "l{$number}-credit", 'Give a debit or a credit, not both.', null, $number);
            }

            $lines[] = [
                'account_id' => ctype_digit($row['account']) ? (int) $row['account'] : null,
                'amount_minor' => ($debit?->minor() ?? 0) - ($credit?->minor() ?? 0),
                'contact_id' => ctype_digit($row['contact']) ? (int) $row['contact'] : null,
                'memo' => $row['memo'] === '' ? null : $row['memo'],
            ];
        }

        return count($problems->summary()) > $before ? null : $lines;
    }

    /**
     * The debits, the credits and the difference of what can be read.
     *
     * @return array{debits: Money, credits: Money, difference: Money}
     */
    public function totals(): array
    {
        $debits = Money::zero();
        $credits = Money::zero();

        foreach ($this->rows as $row) {
            $debits = $debits->plus(self::read($row['debit']) ?? Money::zero());
            $credits = $credits->plus(self::read($row['credit']) ?? Money::zero());
        }

        return ['debits' => $debits, 'credits' => $credits, 'difference' => $debits->minus($credits)->abs()];
    }

    /** "Balanced: ...", "Out of balance by $1.00: ...", as the balance bar says it. */
    public static function balanceSentence(Money $debits, Money $credits): string
    {
        $difference = $debits->minus($credits);

        if ($difference->isZero()) {
            return 'Balanced: debits equal credits.';
        }

        return sprintf('Out of balance by %s: %s are more than %s.', $difference->abs()->format(), $difference->isPositive() ? 'debits' : 'credits', $difference->isPositive() ? 'credits' : 'debits');
    }

    /** @param list<array{account: string, debit: string, credit: string, contact: string, memo: string}> $rows */
    private function with(array $rows): self
    {
        return new self($this->date, $this->memo, $rows, $this->version, $this->key, $this->reverseOn);
    }

    private function amount(string $text, int $number, string $side, Problems $problems): ?Money
    {
        if ($text === '') {
            return Money::zero();
        }

        try {
            $amount = AmountParser::parse($text);
        } catch (AmountException $exception) {
            $problems->add("Line {$number}'s {$side} can't be read as an amount: {$exception->getMessage()}", "l{$number}-{$side}", "This can't be read as an amount: {$exception->getMessage()}", null, $number);

            return null;
        }

        if ($amount->isNegative()) {
            $problems->add("Line {$number}'s {$side} is below zero. Enter it without a minus sign, in the other column.", "l{$number}-{$side}", 'Enter it without a minus sign, in the other column.', null, $number);

            return null;
        }

        return $amount;
    }

    private static function read(string $text): ?Money
    {
        if ($text === '') {
            return null;
        }

        try {
            $amount = AmountParser::parse($text);
        } catch (AmountException) {
            return null;
        }

        return $amount->isNegative() ? null : $amount;
    }

    /** @param array{account: string, debit: string, credit: string, contact: string, memo: string} $row */
    private static function isEmpty(array $row): bool
    {
        return implode('', $row) === '';
    }

    /** @return array{account: string, debit: string, credit: string, contact: string, memo: string} */
    private static function emptyRow(): array
    {
        return ['account' => '', 'debit' => '', 'credit' => '', 'contact' => '', 'memo' => ''];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
