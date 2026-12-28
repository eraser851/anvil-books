<?php

namespace App\Http\Recurring;

use Anvil\Core\Money;
use App\Http\Books\EntryForm;
use App\Http\Books\Problems;
use App\Http\Expenses\ExpenseForm;
use App\Http\Sales\InvoiceForm;
use App\Http\Sales\Settling;
use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\RequestKeys;
use App\Ledger\Dates;
use App\Models\Item;
use App\Models\Schedule;
use App\Recurring\ScheduleDates;
use App\Recurring\ScheduleForms;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * A schedule's form as typed (mockups/books-0.12: schedule-bill,
 * schedule-expense, schedule-invoice, schedule-journal, schedule-change): its
 * name and when it comes, and what it fills in, which is the form of the
 * document itself, so its fields, lines and lists are the ones a person knows:
 * App\Http\Expenses\ExpenseForm for a bill and an expense,
 * App\Http\Sales\InvoiceForm and App\Http\Books\EntryForm. The document's own
 * date is not on it: it is the date due.
 *
 * An amount left empty is asked for each time, so an empty one stays empty here
 * and is never read as 0.00.
 */
final class ScheduleForm
{
    /**
     * @param  int|null  $version  the version a change was opened at; null for a new schedule
     * @param  string  $key  a new schedule's form key: the same form sent twice makes one schedule
     * @param  string  $from  the id of the document "Repeat this" filled it from, or nothing
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly string $every,
        public readonly string $unit,
        public readonly string $first,
        public readonly string $last,
        public readonly string $times,
        public readonly ExpenseForm|InvoiceForm|EntryForm $document,
        public readonly ?int $version,
        public readonly string $key,
        public readonly string $from = '',
    ) {}

    /** A new schedule's form: every month from today, with nothing filled in. */
    public static function blank(string $kind, string $today): self
    {
        $key = (string) Str::uuid();

        return new self($kind, '', '1', Schedule::UNIT_MONTH, $today, '', '', match ($kind) {
            Schedule::KIND_INVOICE => InvoiceForm::blank('', ''),
            Schedule::KIND_JOURNAL => EntryForm::blank(),
            default => ExpenseForm::blank(''),
        }, null, $key);
    }

    /**
     * A new schedule's form filled from a document (Repeats).
     *
     * @param  array<string, mixed>  $values  contact_id, account_id, method, memo
     * @param  list<array<string, mixed>>  $lines  as App\Recurring\ScheduleForms keeps them
     */
    public static function filledFrom(string $kind, array $values, array $lines, string $today, int $from): self
    {
        return new self($kind, '', '1', Schedule::UNIT_MONTH, $today, '', '', self::document($kind, $values, $lines), null, (string) Str::uuid(), (string) $from);
    }

    /** The form of a change: the schedule as it is. */
    public static function of(Schedule $schedule): self
    {
        $values = ScheduleForms::valuesOf($schedule);

        return new self(
            $schedule->kind, $values['name'], (string) $values['every'], $values['unit'], (string) $values['first_date'], (string) $values['last_date'], (string) $values['times'],
            self::document($schedule->kind, $values, ScheduleForms::linesOf($schedule)), $schedule->version, '',
        );
    }

    /** The form as sent, with what a newly chosen item fills in its line. */
    public static function fromRequest(Request $request, string $kind): self
    {
        $text = static fn (string $name): string => is_string($request->input($name)) ? trim((string) $request->input($name)) : '';
        $version = $text('version');

        return new self(
            $kind, $text('name'), $text('every'), $text('unit'), $text('first_date'), $text('last_date'), $text('times'),
            match ($kind) {
                Schedule::KIND_INVOICE => self::withItems(InvoiceForm::fromRequest($request)),
                Schedule::KIND_JOURNAL => EntryForm::fromRequest($request),
                default => ExpenseForm::fromRequest($request),
            },
            ctype_digit($version) && strlen($version) < 10 ? (int) $version : null,
            RequestKeys::postedFormKey($text('form_key')) ?? (string) Str::uuid(),
            ctype_digit($text('from')) && strlen($text('from')) < 19 ? $text('from') : '',
        );
    }

    public function with(ExpenseForm|InvoiceForm|EntryForm $document): self
    {
        return new self($this->kind, $this->name, $this->every, $this->unit, $this->first, $this->last, $this->times, $document, $this->version, $this->key, $this->from);
    }

    /** The same form with one more empty line, or null when it holds no more. */
    public function withRow(): ?self
    {
        $document = $this->document;

        return match (true) {
            $document instanceof ExpenseForm => $document->takesARow() ? $this->with($document->withRow()) : null,
            count($document->rows) >= InvoiceForm::MOST_ROWS => null,
            $document instanceof EntryForm => $this->with($document->withRow()),
            default => $this->with(self::invoice($document->customer, $document->memo, [...$document->rows, ...InvoiceForm::blank('', '')->rows])),
        };
    }

    /** The same form without line $number (from 1). */
    public function withoutRow(int $number): self
    {
        $document = $this->document;

        if (! $document instanceof InvoiceForm) {
            return $this->with($document->withoutRow($number));
        }

        $rows = $document->rows;
        unset($rows[$number - 1]);

        return $this->with(self::invoice($document->customer, $document->memo, $rows === [] ? InvoiceForm::blank('', '')->rows : array_values($rows)));
    }

    /**
     * The fields as App\Recurring\Schedules takes them. An amount that can't be read is a problem on its field.
     *
     * @param  bool  $taxShown  whether an invoice's lines offer the Taxable choice
     * @return array<string, mixed>
     */
    public function fields(Problems $problems, bool $taxShown): array
    {
        $document = $this->document;

        return [
            'name' => $this->name, 'every' => $this->every, 'unit' => $this->unit,
            'first_date' => $this->first, 'last_date' => $this->last, 'times' => $this->times, 'memo' => $document->memo,
        ] + match (true) {
            $document instanceof ExpenseForm => [
                'contact_id' => $document->vendor,
                'account_id' => $document->money,
                'method' => $document->method,
                'amount_minor' => Settling::amount($document->amount, $problems, $this->kind === Schedule::KIND_BILL ? 'b-amount' : 'x-amount', 'the amount'),
                'lines' => $document->lines($problems),
            ],
            $document instanceof InvoiceForm => ['contact_id' => $document->customer, 'lines' => $document->fields($problems, $taxShown)['lines'] ?? []],
            default => ['lines' => self::entryLines($document, $problems)],
        };
    }

    /** Its dates as typed, or null while they can't be worked out. */
    public function dates(): ?ScheduleDates
    {
        $whole = static fn (string $typed, int $most): bool => preg_match('/\A[1-9]\d{0,2}\z/', $typed) === 1 && (int) $typed <= $most;

        if (! Dates::isDate($this->first) || ! $whole($this->every, ScheduleForms::MOST_EVERY) || ! in_array($this->unit, Schedule::UNITS, true)
            || ($this->last !== '' && ! Dates::isDate($this->last)) || ($this->times !== '' && ! $whole($this->times, ScheduleForms::MOST_TIMES))) {
            return null;
        }

        return new ScheduleDates($this->first, (int) $this->every, $this->unit, $this->last === '' ? null : $this->last, $this->times === '' ? null : (int) $this->times);
    }

    /**
     * An entry's lines, with an amount only where one was typed.
     *
     * @return list<array<string, mixed>>
     */
    private static function entryLines(EntryForm $form, Problems $problems): array
    {
        $lines = $form->lines($problems) ?? [];

        foreach ($lines as $index => $line) {
            if ($form->rows[$index]['debit'] === '' && $form->rows[$index]['credit'] === '') {
                $lines[$index]['amount_minor'] = null;
            }
        }

        return $lines;
    }

    /**
     * What a schedule or a document says, as its form would have it typed.
     *
     * @param  array<string, mixed>  $values
     * @param  list<array<string, mixed>>  $lines
     */
    private static function document(string $kind, array $values, array $lines): ExpenseForm|InvoiceForm|EntryForm
    {
        $contact = (string) ($values['contact_id'] ?? '');
        $memo = (string) ($values['memo'] ?? '');

        if ($kind === Schedule::KIND_JOURNAL) {
            return new EntryForm('', $memo, array_map(static function (array $line): array {
                $amount = $line['amount_minor'] === null ? null : Money::ofMinor(abs($line['amount_minor']))->plain();

                return [
                    'account' => (string) $line['account_id'], 'debit' => $line['amount_minor'] > 0 ? (string) $amount : '', 'credit' => $line['amount_minor'] < 0 ? (string) $amount : '',
                    'contact' => (string) $line['contact_id'], 'memo' => (string) $line['memo'],
                ];
            }, $lines));
        }

        if ($kind === Schedule::KIND_INVOICE) {
            return self::invoice($contact, $memo, array_map(static fn (array $line): array => [
                'item' => (string) $line['item_id'], 'shown_item' => (string) $line['item_id'], 'description' => (string) $line['description'],
                'quantity' => $line['quantity'] === null ? '' : InvoiceArithmetic::quantityText($line['quantity']),
                'price' => $line['unit_price_minor'] === null ? '' : Settling::typed($line['unit_price_minor']),
                'account' => (string) $line['account_id'], 'taxable' => (bool) $line['taxable'],
            ], $lines));
        }

        return self::moneyOut($values, $lines);
    }

    /**
     * What a schedule fills in of a bill's or an expense's form; an amount it leaves empty is empty here too.
     *
     * @param  array<string, mixed>  $values  contact_id, account_id, method, memo; and date and amount_minor once it is a document's
     * @param  list<array<string, mixed>>  $lines
     */
    public static function moneyOut(array $values, array $lines): ExpenseForm
    {
        $amounts = array_column($lines, 'amount_minor');
        $amount = $values['amount_minor'] ?? ($amounts === [] || in_array(null, $amounts, true) ? null : array_sum($amounts));
        $typed = static fn (?int $minor): string => $minor === null ? '' : Settling::typed($minor);
        $contact = (string) ($values['contact_id'] ?? '');

        return new ExpenseForm(
            (string) ($values['date'] ?? ''), (string) ($values['account_id'] ?? ''), $contact, $contact, '', (string) ($values['method'] ?? ''), '', $typed($amount), (string) ($values['memo'] ?? ''),
            array_map(static fn (array $line): array => ['account' => (string) $line['account_id'], 'amount' => $typed($line['amount_minor']), 'memo' => (string) $line['memo']], $lines),
            null, RequestKeys::make(),
        );
    }

    /** An item just chosen fills its line, as it does on an invoice's draft; the line keeps its own copy after that. */
    private static function withItems(InvoiceForm $form): InvoiceForm
    {
        $rows = $form->rows;

        foreach ($rows as $index => $row) {
            $item = $row['item'] === $row['shown_item'] || ! ctype_digit($row['item']) ? null : Item::query()->find((int) $row['item']);

            if ($item !== null) {
                $rows[$index] = [
                    'item' => $row['item'], 'shown_item' => $row['item'], 'description' => $item->description ?? $item->name, 'quantity' => $row['quantity'] === '' ? '1' : $row['quantity'],
                    'price' => Settling::typed($item->unit_price_minor), 'account' => (string) $item->account_id, 'taxable' => (bool) $item->taxable,
                ];
            }
        }

        return self::invoice($form->customer, $form->memo, $rows === [] ? InvoiceForm::blank('', '')->rows : $rows);
    }

    /**
     * What a schedule keeps of an invoice's form: no dates, no terms and no note, which are the draft's own.
     *
     * @param  list<array{item: string, shown_item: string, description: string, quantity: string, price: string, account: string, taxable: bool}>  $rows
     */
    private static function invoice(string $customer, string $memo, array $rows): InvoiceForm
    {
        return new InvoiceForm($customer, '', '', '', '', '', '', $memo, $rows, null, '');
    }
}
