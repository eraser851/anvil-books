<?php

namespace App\Recurring;

use Anvil\Core\Money;
use App\Bills\BillAccounts;
use App\Bills\BillForms;
use App\Expenses\ExpenseForms;
use App\Expenses\Expenses;
use App\Invoicing\DocumentLines;
use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\Schedule;
use App\Models\ScheduleLine;

/**
 * The form of a schedule, read and checked (the recurring documents plan's
 * sections L and N).
 *
 * Fields: ['name' => string, 'every' => int, 'unit' => 'week' or 'month',
 * 'first_date' => 'YYYY-MM-DD', 'last_date' => ?'YYYY-MM-DD', 'times' => ?int,
 * 'memo' => ?string, 'lines' => list of lines], and by kind:
 *  - invoice: 'contact_id', the customer. A line is an invoice draft's
 *    (App\Invoicing\DocumentLines): what it leaves out comes from its item.
 *  - bill: 'contact_id', the vendor. A line: ['account_id' => int,
 *    'amount_minor' => ?int, 'memo' => ?string].
 *  - expense: 'contact_id' if it names a vendor, 'account_id', the account it
 *    is paid from, and 'method' => ?string. A line is a bill's.
 *  - journal: a line is a bill's, with the ledger's sign (plus is a debit),
 *    and 'contact_id' => ?int.
 * A bill's and an expense's form may give 'amount_minor' too, the whole amount.
 * It is not kept, since the lines say it, but it must be what they come to. A
 * field another kind has is left out.
 *
 * What is filled in is checked by the rules of the document it becomes, except
 * what may be left empty to be asked for each time: a line's amount, or an
 * invoice line's quantity or unit price. What depends on the document's date
 * (closed books, a start date, the sales tax rate) is asked when it is made.
 *
 * The same rules say what is to be repaired in a schedule that worked before:
 * their refusals that are about an account or a contact.
 */
final class ScheduleForms
{
    public const NAME_LIMIT = 120;

    /** The most weeks or months between two dates. */
    public const MOST_EVERY = 99;

    /** The most dates a schedule can be given. */
    public const MOST_TIMES = 999;

    /** The refusals that are about an account or a contact the schedule names. */
    private const OF_WHAT_IT_NAMES = [
        Reasons::RETIRED_ACCOUNT, Reasons::ACCOUNT_NOT_ALLOWED_ON_BILL, Reasons::ACCOUNT_NOT_ALLOWED_ON_EXPENSE, Reasons::ACCOUNT_NOT_INCOME, Reasons::ACCOUNT_NOT_MONEY,
        Reasons::VENDOR_RETIRED, Reasons::CUSTOMER_RETIRED, Reasons::NOT_A_CUSTOMER,
    ];

    public function __construct(
        private readonly ExpenseForms $expenses,
        private readonly Lock $lock,
    ) {}

    /**
     * The fields as the tables keep them.
     *
     * @param  array<string, mixed>  $fields
     * @param  Schedule|null  $was  the schedule, when it is changed
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} the schedule's columns, and its lines'
     *
     * @throws Refused with every reason
     */
    public function read(string $kind, array $fields, ?Schedule $was = null): array
    {
        $refusals = [];
        $values = [
            'name' => (string) SettlementForms::text($fields['name'] ?? null),
            'contact_id' => $kind === Schedule::KIND_JOURNAL ? null : ExpenseForms::id($fields['contact_id'] ?? null),
            'every' => SettlementForms::integer($fields['every'] ?? null),
            'unit' => SettlementForms::text($fields['unit'] ?? null),
            'first_date' => SettlementForms::text($fields['first_date'] ?? null),
            'last_date' => SettlementForms::text($fields['last_date'] ?? null),
            'times' => self::optional($fields['times'] ?? null),
            'memo' => SettlementForms::text($fields['memo'] ?? null),
            'account_id' => $kind === Schedule::KIND_EXPENSE ? SettlementForms::integer($fields['account_id'] ?? null) : null,
            'method' => $kind === Schedule::KIND_EXPENSE ? SettlementForms::text($fields['method'] ?? null) : null,
        ];

        array_push($refusals, ...self::name($values['name']), ...$this->howOften($values, $was));
        $given = is_array($fields['lines'] ?? null) ? array_values($fields['lines']) : [];
        $lines = $kind === Schedule::KIND_INVOICE ? self::invoiceLines($given, $refusals) : self::amountLines($kind, $given, $refusals);

        array_push($refusals, ...$this->filledIn($kind, $values, $lines ?? []));

        // Lines that could not be read are not asked about further, only that.
        if ($lines === null) {
            $refusals = array_values(array_filter($refusals, static fn (Refusal $refusal): bool => $refusal->reason !== Reasons::NO_LINES && $refusal->reason !== Reasons::FEWER_THAN_TWO_LINES));
        } elseif (in_array($kind, [Schedule::KIND_BILL, Schedule::KIND_EXPENSE], true) && array_key_exists('amount_minor', $fields)) {
            array_push($refusals, ...self::wholeAmount(self::optional($fields['amount_minor']), self::total($kind, $lines)));
        }

        if ($refusals !== []) {
            throw new Refused($refusals);
        }

        return [$values, $lines ?? []];
    }

    /** The schedule's columns as read() gives them. @return array<string, mixed> */
    public static function valuesOf(Schedule $schedule): array
    {
        $plain = static fn (?string $date): ?string => $date === null ? null : Dates::plain($date);

        return [
            'name' => $schedule->name,
            'contact_id' => $schedule->contact_id,
            'every' => $schedule->every,
            'unit' => $schedule->unit,
            'first_date' => $plain($schedule->first_date),
            'last_date' => $plain($schedule->last_date),
            'times' => $schedule->times,
            'memo' => $schedule->memo,
            'account_id' => $schedule->account_id,
            'method' => $schedule->method,
        ];
    }

    /** Its lines as read() gives them. @return list<array<string, mixed>> */
    public static function linesOf(Schedule $schedule): array
    {
        return array_values($schedule->lines->map(static fn (ScheduleLine $line): array => [
            'item_id' => $line->item_id,
            'account_id' => $line->account_id,
            'contact_id' => $line->contact_id,
            'description' => $line->description,
            'quantity' => $line->quantity,
            'unit_price_minor' => $line->unit_price_minor,
            'amount_minor' => $line->amount_minor,
            'taxable' => $line->taxable,
            'memo' => $line->memo,
        ])->all());
    }

    /**
     * What the schedule fills in, in cents: a bill's or an expense's whole
     * amount, a journal entry's debits, an invoice's lines before sales tax.
     * Null when any of it is left empty.
     */
    public function amount(Schedule $schedule): ?int
    {
        return self::total($schedule->kind, self::linesOf($schedule));
    }

    /** @return list<Repair> the accounts and contacts that stop its document from being made, each once */
    public function toRepair(Schedule $schedule): array
    {
        $repairs = [];

        foreach ($this->filledIn($schedule->kind, self::valuesOf($schedule), self::linesOf($schedule)) as $refusal) {
            if (! in_array($refusal->reason, self::OF_WHAT_IT_NAMES, true)) {
                continue;
            }

            $account = match (true) {
                $refusal->line !== null => $schedule->lines[$refusal->line - 1]->account,
                $refusal->reason === Reasons::ACCOUNT_NOT_MONEY => $schedule->account,
                default => null,
            };
            $name = $account === null ? (string) $schedule->contact?->name : "{$account->code} {$account->name}";
            $repairs[$name] ??= new Repair($name, $refusal);
        }

        return array_values($repairs);
    }

    /** A number that may be left out: null when it was, and 0, which is refused, when it is not a whole number. */
    private static function optional(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (SettlementForms::integer($value) ?? 0);
    }

    /** @return list<Refusal> */
    private static function name(string $name): array
    {
        return match (true) {
            $name === '' => [Refusal::of(Reasons::NAME_REQUIRED, 'Give the schedule a name.')],
            mb_strlen($name) > self::NAME_LIMIT => [Refusal::of(Reasons::TOO_LONG, 'A schedule\'s name is at most '.self::NAME_LIMIT.' characters.')],
            default => [],
        };
    }

    /**
     * How often, from when and until when.
     *
     * @param  array<string, mixed>  $values
     * @return list<Refusal>
     */
    private function howOften(array $values, ?Schedule $was): array
    {
        $refusals = [];
        [$first, $last, $times] = [$values['first_date'], $values['last_date'], $values['times']];

        if ($values['every'] === null || $values['every'] < 1 || $values['every'] > self::MOST_EVERY || ! in_array($values['unit'], Schedule::UNITS, true)) {
            $refusals[] = Refusal::of(Reasons::HOW_OFTEN_INVALID);
        }

        if ($first === null) {
            $refusals[] = Refusal::of(Reasons::DATE_REQUIRED, 'Give the first date.');
        } elseif (! Dates::isDate($first)) {
            $refusals[] = Refusal::of(Reasons::DATE_INVALID, 'The first date is not a date.');
            $first = null;
        } elseif ($was === null || Dates::plain((string) $was->first_date) !== $first) {
            $start = $this->lock->booksStart();

            if ($start !== null && $first < $start) {
                $refusals[] = Refusal::of(Reasons::BEFORE_BOOKS_START, sprintf('The books start on %s. Give a first date on or after that.', Dates::words($start)));
            }
        }

        if ($last !== null && ! Dates::isDate($last)) {
            $refusals[] = Refusal::of(Reasons::DATE_INVALID, 'The last date is not a date.');
        } elseif ($last !== null && $first !== null && $last < $first) {
            $refusals[] = Refusal::of(Reasons::LAST_DATE_BEFORE_FIRST, sprintf('The last date, %s, is before the first, %s.', Dates::words($last), Dates::words($first)));
        }

        if ($times !== null && ($times < 1 || $times > self::MOST_TIMES)) {
            $refusals[] = Refusal::of(Reasons::TIMES_INVALID);
        }

        if ($last !== null && $times !== null) {
            $refusals[] = Refusal::of(Reasons::LAST_DATE_AND_TIMES);
        }

        return $refusals;
    }

    /**
     * An invoice's lines, by the rules of its draft.
     *
     * @param  list<mixed>  $given
     * @param  list<Refusal>  $refusals  what cannot be kept is added
     * @return list<array<string, mixed>>|null null when they cannot be read
     */
    private static function invoiceLines(array $given, array &$refusals): ?array
    {
        $wrong = [];
        $kept = DocumentLines::kept(array_map(static fn (mixed $line): array => is_array($line) ? $line : [], $given), $wrong, 'An invoice');

        if ($wrong !== []) {
            array_push($refusals, ...$wrong);

            return null;
        }

        return array_map(static fn (array $line): array => [
            'item_id' => $line['item_id'],
            'account_id' => $line['account_id'],
            'contact_id' => null,
            'description' => $line['description'],
            'quantity' => $line['quantity'],
            'unit_price_minor' => $line['unit_price_minor'],
            'amount_minor' => null,
            'taxable' => $line['taxable'],
            'memo' => null,
        ], $kept);
    }

    /**
     * The lines of a bill, an expense or a journal entry.
     *
     * @param  list<mixed>  $given
     * @param  list<Refusal>  $refusals  what cannot be kept is added
     * @return list<array<string, mixed>>|null null when they cannot be read
     */
    private static function amountLines(string $kind, array $given, array &$refusals): ?array
    {
        $lines = [];
        $wrong = [];

        foreach ($given as $index => $line) {
            $line = is_array($line) ? $line : [];
            $amount = $line['amount_minor'] ?? null;

            if ($amount !== null && $amount !== '' && SettlementForms::integer($amount) === null) {
                $wrong[] = Refusal::of(Reasons::AMOUNT_INVALID, sprintf('Line %d has an amount that can\'t be read. Give one, or leave it empty to be asked each time.', $index + 1), $index + 1);
            }

            $lines[] = [
                'item_id' => null,
                'account_id' => SettlementForms::integer($line['account_id'] ?? null),
                'contact_id' => $kind === Schedule::KIND_JOURNAL ? ExpenseForms::id($line['contact_id'] ?? null) : null,
                'description' => null,
                'quantity' => null,
                'unit_price_minor' => null,
                'amount_minor' => SettlementForms::integer($amount),
                'taxable' => false,
                'memo' => SettlementForms::text($line['memo'] ?? null),
            ];
        }

        array_push($refusals, ...$wrong);

        return $wrong === [] ? $lines : null;
    }

    /**
     * Why the document would be refused for what the schedule fills in.
     *
     * @param  array<string, mixed>  $values
     * @param  list<array<string, mixed>>  $lines
     * @return list<Refusal>
     */
    private function filledIn(string $kind, array $values, array $lines): array
    {
        $contact = $values['contact_id'] === null ? null : Contact::query()->find($values['contact_id']);

        return [
            ...match ($kind) {
                Schedule::KIND_INVOICE => InvoiceDrafts::customerRefusals($contact),
                Schedule::KIND_BILL => BillForms::vendor($values['contact_id'], $contact, true),
                Schedule::KIND_EXPENSE => [...Expenses::vendor($values['contact_id'], $contact), ...$this->expenses->paidThrough($values['account_id'], $values['method'])],
                default => [],
            },
            ...$this->expenses->referenceAndMemo(null, $values['memo']),
            ...match ($kind) {
                Schedule::KIND_INVOICE => self::ofAnInvoice($lines),
                Schedule::KIND_JOURNAL => self::ofAnEntry($lines),
                default => $this->ofMoneyOut($kind, $values['contact_id'], $lines),
            },
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<Refusal>
     */
    private static function ofAnInvoice(array $lines): array
    {
        $figures = InvoiceArithmetic::figures($lines, false, null);
        $refusals = array_filter(
            DocumentLines::refusals(DocumentLines::withAmounts($lines, $figures), $figures, 'The schedule has no line. Add at least one.'),
            static fn (Refusal $refusal): bool => $refusal->line === null || match ($refusal->reason) {
                // Left empty, to be asked for.
                Reasons::QUANTITY_NOT_ABOVE_ZERO => $lines[$refusal->line - 1]['quantity'] !== null,
                Reasons::ZERO_LINE => $lines[$refusal->line - 1]['unit_price_minor'] !== null,
                default => true,
            },
        );

        return [...array_values($refusals), ...match (true) {
            $figures->tooLarge => [Refusal::of(Reasons::AMOUNT_TOO_LARGE)],
            $lines === [] || ! $figures->complete => [],
            $figures->taxableLinesMinor < 0 => [Refusal::of(Reasons::TAXABLE_BELOW_ZERO)],
            $figures->subtotalMinor <= 0 => [Refusal::of(Reasons::TOTAL_NOT_ABOVE_ZERO)],
            default => [],
        }];
    }

    /**
     * A bill's lines and an expense's.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<Refusal>
     */
    private function ofMoneyOut(string $kind, ?int $contactId, array $lines): array
    {
        $isBill = $kind === Schedule::KIND_BILL;
        $rows = array_map(static fn (array $line): array => ['account_id' => $line['account_id'], 'amount_minor' => $line['amount_minor'], 'memo' => $line['memo']], $lines);
        $refusals = array_values(array_filter(
            $this->expenses->lines($rows, null, ! $isBill && $contactId === null, $isBill ? 'bill' : 'payment', false, $isBill ? BillAccounts::refusals(...) : null),
            // Left empty, to be asked for.
            static fn (Refusal $refusal): bool => $refusal->reason !== Reasons::AMOUNT_INVALID,
        ));
        $total = self::total($kind, $lines);

        return $lines === [] || $total === null ? $refusals : [...$refusals, ...$this->expenses->amount($total)];
    }

    /**
     * A journal entry's lines, as its posting would ask, but for the contact receivables and payables need.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<Refusal>
     */
    private static function ofAnEntry(array $lines): array
    {
        if (count($lines) < 2) {
            return [Refusal::of(Reasons::FEWER_THAN_TWO_LINES)];
        }

        if (count($lines) > DocumentLines::MAX_LINES) {
            return [Refusal::of(Reasons::TOO_MANY_LINES, 'A journal entry on a schedule has at most '.DocumentLines::MAX_LINES.' lines.')];
        }

        $refusals = [];
        $accounts = LedgerAccount::query()->whereIn('id', array_filter(array_column($lines, 'account_id')))->get()->keyBy('id');
        $contacts = Contact::query()->whereIn('id', array_filter(array_column($lines, 'contact_id')))->pluck('id')->all();

        foreach ($lines as $index => $line) {
            $no = $index + 1;
            $account = $line['account_id'] === null ? null : $accounts->get($line['account_id']);

            if ($account === null) {
                $refusals[] = Refusal::of(Reasons::UNKNOWN_ACCOUNT, 'Choose an account that is in the chart.', $no);
            } elseif ($account->isRetired()) {
                $refusals[] = Refusal::of(Reasons::RETIRED_ACCOUNT, "{$account->code} {$account->name} is retired, so nothing new can be put on it.", $no);
            }

            if ($line['contact_id'] !== null && ! in_array($line['contact_id'], $contacts, true)) {
                $refusals[] = Refusal::of(Reasons::UNKNOWN_CONTACT, "Line {$no} names a contact that does not exist.", $no);
            }

            if ($line['amount_minor'] === 0) {
                $refusals[] = Refusal::of(Reasons::ZERO_AMOUNT, null, $no);
            } elseif (abs((int) $line['amount_minor']) > ExpenseForms::AMOUNT_LIMIT) {
                $refusals[] = Refusal::of(Reasons::AMOUNT_TOO_LARGE, null, $no);
            }

            if ($line['memo'] !== null && mb_strlen($line['memo']) > ExpenseForms::LINE_MEMO_LIMIT) {
                $refusals[] = Refusal::of(Reasons::TOO_LONG, 'A line\'s memo is at most '.ExpenseForms::LINE_MEMO_LIMIT.' characters.', $no);
            }
        }

        if (self::total(Schedule::KIND_JOURNAL, $lines) !== null && array_sum(array_column($lines, 'amount_minor')) !== 0) {
            $refusals[] = Refusal::of(Reasons::UNBALANCED);
        }

        return $refusals;
    }

    /** @param  list<array<string, mixed>>  $lines */
    private static function total(string $kind, array $lines): ?int
    {
        if ($kind === Schedule::KIND_INVOICE) {
            $figures = InvoiceArithmetic::figures($lines, false, null);

            return $figures->complete ? $figures->subtotalMinor : null;
        }

        $amounts = array_column($lines, 'amount_minor');

        return in_array(null, $amounts, true) ? null : array_sum($kind === Schedule::KIND_JOURNAL ? array_filter($amounts, static fn (int $amount): bool => $amount > 0) : $amounts);
    }

    /** @return list<Refusal> the whole amount a form gives is what its lines come to, and empty when one of them is */
    private static function wholeAmount(?int $whole, ?int $lines): array
    {
        return match (true) {
            $whole === $lines => [],
            $lines === null => [Refusal::of(Reasons::LINES_NOT_EQUAL_AMOUNT, 'A line\'s amount is empty, so leave the whole amount empty too, or give every line its amount.')],
            $whole === null => [Refusal::of(Reasons::LINES_NOT_EQUAL_AMOUNT, sprintf('The lines add up to %s. Give that as the whole amount, or leave a line\'s amount empty to be asked each time.', Money::ofMinor($lines)->format()))],
            default => [Refusal::of(Reasons::LINES_NOT_EQUAL_AMOUNT, sprintf('The lines add up to %s and the whole amount is %s.', Money::ofMinor($lines)->format(), Money::ofMinor($whole)->format()))],
        };
    }
}
