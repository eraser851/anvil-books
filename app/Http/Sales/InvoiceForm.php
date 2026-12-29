<?php

namespace App\Http\Sales;

use Anvil\Core\AmountException;
use Anvil\Core\AmountParser;
use Anvil\Core\Money;
use App\Http\Books\Problems;
use App\Invoicing\DraftView;
use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * An invoice draft's form as typed (mockups/books-0.7, invoice-draft): the
 * customer, the issue date, the terms and the due date, the lines (item,
 * description, quantity, unit price, account, taxable), the note and the
 * private memo, as text, so a refused form is drawn again with exactly what
 * was typed. The lines are read from "lines[n][field]" (n from 1); a problem
 * found in what was typed names the line as it is drawn.
 *
 * The terms and the due date are drawn as the draft works them out (the
 * customer's terms or the default, the issue date plus the terms). Each comes
 * back with the value it was drawn with ("terms_shown", "due_shown"): left as
 * drawn, it is sent as "work it out" (null), so changing the customer or the
 * issue date moves them; typed over, it is kept as typed.
 *
 * A line whose item has just been chosen (its item differs from the one it
 * was drawn with) sends only the item and the quantity (1 when none is
 * typed), so the item fills the description, price, account and taxable
 * choice; the line keeps its own copy after that. A line with nothing typed
 * in it is left out.
 *
 * A description is one paragraph. Where its box wraps (R233), a line break
 * typed in it is read as a space (R273).
 */
final class InvoiceForm
{
    /** The most lines a form holds. */
    public const MOST_ROWS = 200;

    /**
     * @param  list<array{item: string, shown_item: string, description: string, quantity: string, price: string, account: string, taxable: bool}>  $rows
     */
    public function __construct(
        public readonly string $customer,
        public readonly string $issueDate,
        public readonly string $terms,
        public readonly string $termsShown,
        public readonly string $dueDate,
        public readonly string $dueShown,
        public readonly string $note,
        public readonly string $memo,
        public readonly array $rows,
        public readonly ?int $version,
        public readonly string $key,
    ) {}

    /** A new invoice's form: today's date, the note for new invoices, one empty line. */
    public static function blank(string $date, ?string $note, string $customer = ''): self
    {
        return new self($customer, $date, '', '', '', '', (string) $note, '', [self::emptyRow()], null, (string) Str::uuid());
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
                    'item' => $text($row['item'] ?? ''),
                    'shown_item' => $text($row['shown_item'] ?? ''),
                    'description' => (string) preg_replace('/\s*\R\s*/u', ' ', $text($row['description'] ?? '')),
                    'quantity' => $text($row['quantity'] ?? ''),
                    'price' => $text($row['unit_price'] ?? ''),
                    'account' => $text($row['account'] ?? ''),
                    'taxable' => ($row['taxable'] ?? '') === '1',
                ];
            }
        }

        $version = $request->input('version');
        $key = $text($request->input('form_key'));

        return new self(
            $text($request->input('customer')),
            $text($request->input('issue_date')),
            $text($request->input('terms')),
            $text($request->input('terms_shown')),
            $text($request->input('due_date')),
            $text($request->input('due_shown')),
            is_string($request->input('note')) ? trim((string) $request->input('note')) : '',
            is_string($request->input('memo')) ? trim((string) $request->input('memo')) : '',
            $rows,
            is_string($version) && ctype_digit($version) ? (int) $version : null,
            RequestKeys::postedFormKey($key) ?? (string) Str::uuid(),
        );
    }

    /** The draft as saved, with $blank empty lines after its own (one when it has none). */
    public static function fromView(DraftView $view, int $blank = 0): self
    {
        $draft = $view->draft;
        $rows = array_map(static fn (array $line): array => [
            'item' => $line['item_id'] === null ? '' : (string) $line['item_id'],
            'shown_item' => $line['item_id'] === null ? '' : (string) $line['item_id'],
            'description' => (string) $line['description'],
            'quantity' => $line['quantity'] === null ? '' : InvoiceArithmetic::quantityText($line['quantity']),
            'price' => $line['unit_price_minor'] === null ? '' : Money::ofMinor($line['unit_price_minor'])->toPlainString(),
            'account' => $line['account_id'] === null ? '' : (string) $line['account_id'],
            'taxable' => (bool) $line['taxable'],
        ], $view->lines);

        $blank = $rows === [] ? max(1, $blank) : $blank;

        for ($i = 0; $i < $blank && count($rows) < self::MOST_ROWS; $i++) {
            $rows[] = self::emptyRow();
        }

        $terms = $view->termsDays === null ? '' : (string) $view->termsDays;
        $due = (string) $view->dueDate;

        return new self(
            $draft->contact_id === null ? '' : (string) $draft->contact_id,
            (string) $view->issueDate,
            $terms,
            $draft->terms_days === null ? $terms : '',
            $due,
            $draft->due_date === null ? $due : '',
            (string) $draft->note,
            (string) $draft->memo,
            $rows,
            $draft->version,
            (string) ($draft->form_key ?? Str::uuid()),
        );
    }

    /** The same form with one more empty line. */
    public function withRow(): self
    {
        return count($this->rows) >= self::MOST_ROWS ? $this : $this->with([...$this->rows, self::emptyRow()]);
    }

    /** The same form without line $number (from 1). */
    public function withoutRow(int $number): self
    {
        $rows = $this->rows;
        unset($rows[$number - 1]);

        return $this->with(array_values($rows));
    }

    /** How many of the lines have nothing typed in them. */
    public function blankRows(): int
    {
        return count(array_filter($this->rows, self::isEmpty(...)));
    }

    /** @return list<int> the ids of the items, accounts and customer the form names, for its lists */
    public function itemIds(): array
    {
        return array_values(array_map('intval', array_filter(array_column($this->rows, 'item'), 'ctype_digit')));
    }

    /** @return list<int> */
    public function accountIds(): array
    {
        return array_values(array_map('intval', array_filter(array_column($this->rows, 'account'), 'ctype_digit')));
    }

    /**
     * The draft's fields as InvoiceDrafts takes them, or null when something
     * typed can't be read (a date, the terms, a price): each problem is added,
     * marked on its field. $taxShown is whether the lines offer the Taxable
     * choice; when they don't, no line is taxable.
     *
     * @return array<string, mixed>|null
     */
    public function fields(Problems $problems, bool $taxShown): ?array
    {
        $before = count($problems->summary());

        foreach (['issue_date' => [$this->issueDate, 'd-date', 'issue date'], 'due_date' => [$this->dueDate, 'd-due', 'due date']] as [$value, $id, $words]) {
            if ($value !== '' && ! Dates::isDate($value)) {
                $problems->add("Enter the {$words} as a whole date, such as 2027-02-03.", $id);
            }
        }

        $terms = null;

        if ($this->terms !== '' && $this->terms !== $this->termsShown) {
            if (! ctype_digit($this->terms) || (int) $this->terms > 365) {
                $problems->add('Payment terms are a whole number of days from 0 (due on receipt) to 365.', 'd-terms');
            } else {
                $terms = (int) $this->terms;
            }
        }

        $lines = [];

        foreach ($this->rows as $index => $row) {
            if (self::isEmpty($row)) {
                continue;
            }

            $number = $index + 1;
            $item = ctype_digit($row['item']) ? (int) $row['item'] : null;
            $chosen = $item !== null && $row['item'] !== $row['shown_item'];

            if ($chosen) {
                $lines[] = ['item_id' => $item, 'quantity' => $row['quantity'] === '' ? '1' : $row['quantity']] + ($taxShown ? [] : ['taxable' => false]);

                continue;
            }

            $price = null;

            if ($row['price'] !== '') {
                try {
                    $price = AmountParser::parse($row['price'])->minor();
                } catch (AmountException $exception) {
                    $problems->add("Line {$number}'s unit price can't be read as an amount: {$exception->getMessage()}", "d{$number}-price", "This can't be read as an amount: {$exception->getMessage()}", null, $number);
                }
            }

            $lines[] = [
                'item_id' => $item,
                'description' => $row['description'] === '' ? null : $row['description'],
                'quantity' => $row['quantity'] === '' ? null : $row['quantity'],
                'unit_price_minor' => $price,
                'account_id' => ctype_digit($row['account']) ? (int) $row['account'] : null,
                'taxable' => $taxShown && $row['taxable'],
            ];
        }

        if (count($problems->summary()) > $before) {
            return null;
        }

        return [
            'contact_id' => ctype_digit($this->customer) ? (int) $this->customer : null,
            'issue_date' => $this->issueDate === '' ? null : $this->issueDate,
            'due_date' => $this->dueDate === '' || $this->dueDate === $this->dueShown ? null : $this->dueDate,
            'terms_days' => $terms,
            'note' => $this->note === '' ? null : $this->note,
            'memo' => $this->memo === '' ? null : $this->memo,
            'lines' => $lines,
        ];
    }

    /**
     * The row each saved line (from 1) was typed in, so a problem the service
     * names by its line is drawn on the right row when empty rows sat between.
     *
     * @return array<int, int> saved line => row (both from 1)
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

    /** @param list<array{item: string, shown_item: string, description: string, quantity: string, price: string, account: string, taxable: bool}> $rows */
    private function with(array $rows): self
    {
        return new self($this->customer, $this->issueDate, $this->terms, $this->termsShown, $this->dueDate, $this->dueShown, $this->note, $this->memo, $rows, $this->version, $this->key);
    }

    /** @param array{item: string, shown_item: string, description: string, quantity: string, price: string, account: string, taxable: bool} $row */
    private static function isEmpty(array $row): bool
    {
        return $row['item'] === '' && $row['description'] === '' && $row['quantity'] === '' && $row['price'] === '';
    }

    /** @return array{item: string, shown_item: string, description: string, quantity: string, price: string, account: string, taxable: bool} */
    private static function emptyRow(): array
    {
        return ['item' => '', 'shown_item' => '', 'description' => '', 'quantity' => '', 'price' => '', 'account' => '', 'taxable' => false];
    }
}
