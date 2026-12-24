<?php

namespace App\Banking;

use App\Expenses\Expenses;
use App\Expenses\SalesTaxPayments;
use App\Expenses\VendorRefunds;
use App\Invoicing\CustomerPayments;
use App\Invoicing\CustomerRefunds;
use App\Ledger\Dates;
use App\Models\BankStart;
use App\Models\BankStartItem;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\JoinClause;

/**
 * What an account's bank lines may be in the books (the bank import plan's
 * section E): suggestions for a person to confirm. Nothing is matched or
 * written here, and nothing is locked.
 *
 * For each bank line that counts and is not matched:
 *
 *  - one line in the books (a money line, or an item of the bank start) of the
 *    same amount, not matched, dated within 7 days; or within 180 days when
 *    both carry the same check number. Two check numbers that differ rule the
 *    pair out (R13). Every line that agrees is an answer;
 *  - when no one line agrees, a group: all the customer payments of one day,
 *    or two to four lines within 7 days, only when one group and no other
 *    adds up to it. The other way too: two to four bank lines to one line in
 *    the books that no single bank line agrees with;
 *  - when two bank lines alike have the same two lines alike as answers, both
 *    to both as well.
 *
 * A line may so have several answers. None is put first, and only an answer
 * whose lines have no other, on either side, may be confirmed in a list.
 *
 * In a group every line goes the same way as the line it explains: money in is
 * explained by money in. A document and its void, neither matched, sum to
 * nothing and are both left out. A person may match the two to each other by
 * hand, with a reason (R13a); lines in the books alone are never suggested.
 *
 * What it costs: five queries, whatever the number of lines. Each side's
 * unmatched lines are read once, a few columns each, and looked up by amount.
 * A group is looked for only among GROUP_CANDIDATES lines at most.
 */
final class BankSuggestions
{
    public const DAYS = 7;

    public const CHECK_DAYS = 180;

    /** The most lines on the side of a group that has several. */
    public const GROUP_LINES = 4;

    /** The most answers of one line to one that are listed. */
    public const ANSWERS_SHOWN = 10;

    /** Among more lines than this no group is looked for: some would add up by chance. */
    public const GROUP_CANDIDATES = 30;

    /** The most lines looked over for a group's candidates. */
    private const WINDOW = 500;

    public function __construct(
        private readonly BankStartReading $starts,
        private readonly BankLineReading $lines,
        private readonly BankMatchReading $matches,
    ) {}

    /** The account's bank lines to match, oldest first, and what is proposed for each. None when it has no bank start. */
    public function read(int $accountId): Suggestions
    {
        $start = $this->starts->standing($accountId);

        if ($start === null || ($bank = $this->bankSide($start)) === []) {
            return new Suggestions($accountId, []);
        }

        $attempts = $this->matches->attempts($this->lines->counting($start)->select('id'));

        return new Suggestions($accountId, self::suggest($bank, $this->booksSide($start), $attempts));
    }

    /**
     * @param  list<SuggestionRow>  $bank  in date order
     * @param  list<SuggestionRow>  $books  in date order
     * @param  array<int, int>  $attempts
     * @return list<SuggestedLine>
     */
    private static function suggest(array $bank, array $books, array $attempts): array
    {
        $inBank = new SuggestionIndex($bank);
        $inBooks = new SuggestionIndex($books);
        $shown = self::ANSWERS_SHOWN;
        /** @var list<array{list<int>, list<int>, SuggestionReason}> $answers places in $bank, places in $books, why */
        $answers = [];
        $ofBank = array_fill(0, count($bank), []);
        $ofBooks = [];
        $more = [];
        $tooMany = [];

        $add = static function (array $b, array $m, SuggestionReason $reason) use (&$answers, &$ofBank, &$ofBooks): void {
            $answers[] = [$b, $m, $reason];
            $key = array_key_last($answers);

            foreach ($b as $place) {
                $ofBank[$place][] = $key;
            }

            foreach ($m as $place) {
                $ofBooks[$place][] = $key;
            }
        };

        $paidOn = self::paymentsByDay($books);

        foreach ($bank as $b => $line) {
            $agree = $inBooks->agreeing($line, $shown + 1);

            foreach (array_slice($agree, 0, $shown) as $m) {
                $add([$b], [$m], $line->number !== null && $line->number === $books[$m]->number ? SuggestionReason::CheckNumber : SuggestionReason::Amount);
            }

            if ($agree !== []) {
                $more[$b] = count($agree) > $shown;

                continue;
            }

            $groups = [];

            for ($day = $line->day - self::DAYS; $line->amount > 0 && $day <= $line->day + self::DAYS; $day++) {
                if (count($paidOn[$day]['places'] ?? []) > 1 && $paidOn[$day]['sum'] === $line->amount) {
                    $groups[implode(',', $paidOn[$day]['places'])] = [$paidOn[$day]['places'], SuggestionReason::DayPayments];
                }
            }

            $near = $inBooks->near($line, self::DAYS, self::GROUP_CANDIDATES, self::WINDOW);
            $tooMany[$b] = $near === null;

            foreach (self::sumsTo($line, $near ?? [], $books) as $places) {
                $groups[implode(',', $places)] ??= [$places, SuggestionReason::Group];
            }

            if (count($groups) === 1) {
                [$places, $reason] = array_values($groups)[0];
                $add([$b], $places, $reason);
            }
        }

        foreach ($books as $m => $line) {
            if ($inBank->agreeing($line, 1) !== []) {
                continue;
            }

            $groups = self::sumsTo($line, $inBank->near($line, self::DAYS, self::GROUP_CANDIDATES, self::WINDOW) ?? [], $bank);

            if (count($groups) === 1) {
                $add($groups[0], [$m], SuggestionReason::Group);
            }
        }

        self::alike($bank, $books, $inBank, $inBooks, $add);

        $suggested = [];

        foreach ($answers as [$b, $m, $reason]) {
            $only = true;

            foreach ($b as $place) {
                $only = $only && count($ofBank[$place]) === 1 && ! ($more[$place] ?? false) && ! ($tooMany[$place] ?? false);
            }

            foreach ($m as $place) {
                $only = $only && count($ofBooks[$place]) === 1 && count($inBank->agreeing($books[$place], 2)) < 2;
            }

            $of = static fn (bool $item): array => array_values(array_map(static fn (int $place): int => $books[$place]->id, array_filter($m, static fn (int $place): bool => $books[$place]->startItem === $item)));

            $suggested[] = new SuggestedMatch(array_map(static fn (int $place): int => $bank[$place]->id, $b), $of(false), $of(true), $reason, $only);
        }

        return array_map(static fn (SuggestionRow $line, int $b): SuggestedLine => new SuggestedLine(
            $line->id,
            $line->date,
            $line->amount,
            $attempts[$line->id] ?? 0,
            array_map(static fn (int $key): SuggestedMatch => $suggested[$key], $ofBank[$b]),
            $more[$b] ?? false,
            $tooMany[$b] ?? false,
        ), $bank, array_keys($bank));
    }

    /**
     * Two bank lines of one day and amount, and two in the books of one day, each an answer of the other two and of
     * nothing else: which is which can't be told and does not matter.
     *
     * @param  list<SuggestionRow>  $bank
     * @param  list<SuggestionRow>  $books
     * @param  Closure(list<int>, list<int>, SuggestionReason): void  $add
     */
    private static function alike(array $bank, array $books, SuggestionIndex $inBank, SuggestionIndex $inBooks, Closure $add): void
    {
        foreach ($bank as $b => $line) {
            $two = $inBooks->agreeing($line, 3);

            if (count($two) !== 2 || $books[$two[0]]->day !== $books[$two[1]]->day) {
                continue;
            }

            $lines = $inBank->agreeing($books[$two[0]], 3);

            if (count($lines) === 2 && $lines[0] === $b && $bank[$lines[1]]->day === $line->day
                && $inBank->agreeing($books[$two[1]], 3) === $lines && $inBooks->agreeing($bank[$lines[1]], 3) === $two) {
                $add($lines, $two, SuggestionReason::Alike);
            }
        }
    }

    /**
     * Each day's customer payments, added up.
     *
     * @param  list<SuggestionRow>  $books
     * @return array<int, array{places: list<int>, sum: int}>
     */
    private static function paymentsByDay(array $books): array
    {
        $days = [];

        foreach ($books as $place => $line) {
            if ($line->payment) {
                $days[$line->day]['places'][] = $place;
                $days[$line->day]['sum'] = ($days[$line->day]['sum'] ?? 0) + $line->amount;
            }
        }

        return $days;
    }

    /**
     * The groups of two to four of these lines that add up to a line; looking stops at the second, since two are none.
     *
     * @param  list<int>  $near  places in $rows, each the same way as the line and smaller
     * @param  list<SuggestionRow>  $rows
     * @return list<list<int>> places in $rows, each group in order
     */
    private static function sumsTo(SuggestionRow $line, array $near, array $rows): array
    {
        $amounts = array_map(static fn (int $place): int => abs($rows[$place]->amount), $near);
        $places = [];

        foreach ($amounts as $index => $amount) {
            $places[$amount][] = $index;
        }

        $found = [];
        // $picked are taken already, in order; the rest of the sum is looked up whole, then one more is taken.
        $search = static function (int $rest, int $from, array $picked) use (&$search, &$found, $amounts, $places, $near): void {
            foreach ($picked === [] ? [] : $places[$rest] ?? [] as $index) {
                if ($index >= $from) {
                    $found[] = array_map(static fn (int $of): int => $near[$of], [...$picked, $index]);
                }
            }

            if (count($picked) + 2 > self::GROUP_LINES) {
                return;
            }

            for ($index = $from, $count = count($amounts); $index < $count && count($found) < 2; $index++) {
                if ($amounts[$index] < $rest) {
                    $search($rest - $amounts[$index], $index + 1, [...$picked, $index]);
                }
            }
        };
        $search(abs($line->amount), 0, []);

        return array_slice($found, 0, 2);
    }

    /** @return list<SuggestionRow> the bank lines that count and are not matched, in date order */
    private function bankSide(BankStart $start): array
    {
        $rows = $this->matches->unmatched($this->lines->counting($start), BankMatchReading::BANK_LINE)->toBase()
            ->orderBy('line_date')->orderBy('id')->get(['id', 'line_date', 'amount_minor', 'check_number']);
        $day = self::days();

        return array_values($rows->map(static fn (object $row): SuggestionRow => new SuggestionRow(
            (int) $row->id, false, $date = Dates::plain((string) $row->line_date), $day($date), (int) $row->amount_minor,
            self::checkNumber((int) $row->amount_minor, $row->check_number), false,
        ))->all());
    }

    /**
     * What is open in the books and not matched, in date order: the start's items, then money lines, less each document
     * whose void is here too.
     *
     * @return list<SuggestionRow>
     */
    private function booksSide(BankStart $start): array
    {
        $documents = [Expenses::SOURCE_TYPE, VendorRefunds::SOURCE_TYPE, SalesTaxPayments::SOURCE_TYPE];
        // A reference is a check's number only on a document paid by check.
        $columns = [
            'ledger_lines.entry_date', 'ledger_lines.entry_id', 'ledger_entries.source_type', 'ledger_entries.reverses_entry_id',
        ];
        $withDocuments = static fn ($query) => $query
            ->leftJoin('expenses', static fn (JoinClause $join) => $join->on('expenses.id', '=', 'ledger_entries.source_id')->whereIn('ledger_entries.source_type', $documents)->where('expenses.method', 'check'))
            ->leftJoin('customer_refunds', static fn (JoinClause $join) => $join->on('customer_refunds.id', '=', 'ledger_entries.source_id')->where('ledger_entries.source_type', CustomerRefunds::SOURCE_TYPE)->where('customer_refunds.method', 'check'))
            ->selectRaw('coalesce(expenses.reference, customer_refunds.reference) as check_number');

        $items = $withDocuments($this->matches->unmatched(BankStartItem::query()->where('bank_start_items.bank_start_id', $start->id), BankMatchReading::START_ITEM)->toBase()
            ->leftJoin('ledger_lines', 'ledger_lines.id', '=', 'bank_start_items.ledger_line_id')
            ->leftJoin('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')
            ->select([...$columns, 'bank_start_items.id', 'bank_start_items.amount_minor', 'bank_start_items.old_date', 'bank_start_items.old_number']))->get();
        $lines = $withDocuments($this->matches->unmatched($this->starts->openLines($start), BankMatchReading::MONEY_LINE)->toBase()
            ->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')
            ->select([...$columns, 'ledger_lines.id', 'ledger_lines.amount_minor']))->get();

        $here = array_flip(array_filter([...$items->pluck('entry_id')->all(), ...$lines->pluck('entry_id')->all()]));
        $undone = [];

        foreach ([...$items, ...$lines] as $row) {
            if ($row->reverses_entry_id !== null && isset($here[$row->reverses_entry_id])) {
                $undone[$row->reverses_entry_id] = $undone[$row->entry_id] = true;
            }
        }

        $day = self::days();
        $rows = [];

        foreach ([[true, $items], [false, $lines]] as [$isItem, $found]) {
            foreach ($found as $row) {
                if ($row->entry_id === null || ! isset($undone[$row->entry_id])) {
                    $date = Dates::plain((string) ($row->entry_date ?? $row->old_date));
                    $rows[] = new SuggestionRow(
                        (int) $row->id, $isItem, $date, $day($date), (int) $row->amount_minor,
                        self::checkNumber((int) $row->amount_minor, $row->entry_id === null ? $row->old_number : $row->check_number),
                        $row->source_type === CustomerPayments::SOURCE_TYPE,
                    );
                }
            }
        }

        usort($rows, static fn (SuggestionRow $a, SuggestionRow $b): int => [$a->day, $b->startItem, $a->id] <=> [$b->day, $a->startItem, $b->id]);

        return $rows;
    }

    /**
     * The number of a check of one's own, to be compared: the digits, with no zeros before them ("#1205", "0001205").
     * None on money in (there it is the customer's check, or a deposit slip), and none that can't be told, so that it
     * never rules a pair out.
     */
    private static function checkNumber(int $amount, ?string $written): ?string
    {
        if ($amount > 0 || $written === null || preg_match('/\A\D*0*([1-9]\d*)\D*\z/', $written, $number) !== 1) {
            return null;
        }

        return $number[1];
    }

    /** @return Closure(string): int a date's day, counted from 1970, each date worked out once */
    private static function days(): Closure
    {
        $utc = new DateTimeZone('UTC');
        $known = [];

        return static function (string $date) use ($utc, &$known): int {
            return $known[$date] ??= intdiv((new DateTimeImmutable($date, $utc))->getTimestamp(), 86400);
        };
    }
}
