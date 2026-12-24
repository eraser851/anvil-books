<?php

namespace App\Banking;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Ledger\Dates;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankMatchLine;
use App\Models\BankStart;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * An account's bank lines as its page in Bank lists them: those to match, the
 * matches that stand, and every line of some days with the bank's balance
 * after it. Only the lines that count under the bank start are here (R27). It
 * only reads, plainly.
 */
final class AccountLines
{
    public const PER_PAGE = 100;

    /** What the list of every line may be limited to. */
    public const STATES = ['matched', 'to-match'];

    public function __construct(
        private readonly AccountsAtTheBank $accounts,
        private readonly BankLineReading $lines,
        private readonly BankMatchReading $matches,
    ) {}

    /**
     * The lines to match, the oldest first.
     *
     * @return array{rows: list<BankLine>, count: int, page: int, last_page: int}
     */
    public function toMatch(BankStart $start, int $page = 1): array
    {
        [$count, $page, $last] = self::paged($this->accounts->toMatch($start)->count(), $page);

        return [
            'rows' => array_values($this->accounts->toMatch($start)->orderBy('line_date')->orderBy('id')->forPage($page, self::PER_PAGE)->get()->all()),
            'count' => $count, 'page' => $page, 'last_page' => $last,
        ];
    }

    /**
     * The matches that stand, the newest bank line first: each match's two sides.
     *
     * @return array{rows: list<array{match: BankMatch, bank: list<BankLine>, books: list<MoneyItem>, amount: int}>, count: int, lines: int, page: int, last_page: int}
     */
    public function matched(BankStart $start, int $page = 1): array
    {
        $standing = static fn (): Builder => BankMatch::query()->where('account_id', $start->account_id)->whereDoesntHave('removal');
        [$count, $page, $last] = self::paged($standing()->count(), $page);
        $newest = DB::table('bank_match_lines')->join('bank_lines', 'bank_lines.id', '=', 'bank_match_lines.bank_line_id')
            ->whereColumn('bank_match_lines.bank_match_id', 'bank_matches.id')->selectRaw('max(bank_lines.line_date)');
        $matches = $standing()->with('lines.bankLine')->orderByDesc($newest)->orderByDesc('id')->forPage($page, self::PER_PAGE)->get();
        $books = $this->booksOf(array_values($matches->modelKeys()));
        $rows = [];

        foreach ($matches as $match) {
            $bank = array_values($match->lines->map(static fn (BankMatchLine $line): ?BankLine => $line->bankLine)->filter()->all());
            $sides = $bank === [] ? $books[$match->id] ?? [] : $bank;
            $rows[] = [
                'match' => $match, 'bank' => $bank, 'books' => $books[$match->id] ?? [],
                'amount' => Money::sum(array_map(static fn (BankLine|MoneyItem $one): Money => Money::ofMinor($one instanceof BankLine ? $one->amount_minor : $one->amountMinor), $sides))->minor(),
            ];
        }

        return ['rows' => $rows, 'count' => $count, 'lines' => $this->lines->counting($start)->count() - $this->accounts->toMatch($start)->count(), 'page' => $page, 'last_page' => $last];
    }

    /**
     * Every line of some days, in date order, with the bank's balance after it, which is worked from the bank start
     * whatever the list is limited to.
     *
     * @param  string|null  $state  one of STATES, or null for every line
     * @return array{rows: list<array{line: BankLine, balance: int, match: int|null, books: list<MoneyItem>}>, opening: int, left_behind: int}
     */
    public function between(BankStart $start, string $from, string $to, ?string $state = null): array
    {
        $opening = Money::ofMinor($start->bank_minor)->plus(Money::ofMinor((string) $this->lines->counting($start)->where('line_date', '<', $from)->sum('amount_minor')));
        $lines = $this->lines->counting($start)->where('line_date', '>=', $from)->where('line_date', '<=', $to)->orderBy('line_date')->orderBy('id')->get();
        $held = [];

        foreach (array_chunk($lines->modelKeys(), 500) as $ids) {
            $held += $this->matches->standing(BankMatchReading::BANK_LINE, array_map(intval(...), $ids));
        }

        $books = $this->booksOf(array_values(array_unique($held)));
        $balance = $opening;
        $rows = [];

        foreach ($lines as $line) {
            $balance = $balance->plus($line->amount());
            $match = $held[$line->id] ?? null;

            if ($state === null || ($state === 'matched') === ($match !== null)) {
                $rows[] = ['line' => $line, 'balance' => $balance->minor(), 'match' => $match, 'books' => $match === null ? [] : $books[$match] ?? []];
            }
        }

        return ['rows' => $rows, 'opening' => $opening->minor(), 'left_behind' => $this->lines->leftBehind($start)->count()];
    }

    /**
     * The same list as a CSV file. The bank's words as the page shows them, a long number by its last four.
     *
     * @param  list<array{line: BankLine, balance: int, match: int|null, books: list<MoneyItem>}>  $rows
     */
    public static function csv(array $rows): string
    {
        $csv = new CsvWriter(['Date', 'The bank\'s words', 'Check number', 'State', 'In the books', 'Amount', 'Balance']);

        foreach ($rows as $row) {
            $csv->row([
                Dates::plain($row['line']->line_date), BankWords::shown($row['line']->description), $row['line']->check_number,
                $row['match'] === null ? 'To match' : 'Matched', implode('; ', array_map(static fn (MoneyItem $item): string => $item->words(), $row['books'])),
                $row['line']->amount(), Money::ofMinor($row['balance']),
            ]);
        }

        return $csv->contents();
    }

    /**
     * What each match has in the books.
     *
     * @param  list<int>  $matches
     * @return array<int, list<MoneyItem>>
     */
    private function booksOf(array $matches): array
    {
        $books = [];

        foreach (array_chunk($matches, 500) as $some) {
            $lines = BankMatchLine::query()->with(['ledgerLine.entry', 'startItem.ledgerLine.entry'])->whereIn('bank_match_id', $some)->whereNull('bank_line_id')->orderBy('id')->get();

            foreach ($lines as $line) {
                $books[$line->bank_match_id][] = match (true) {
                    $line->startItem !== null => MoneyItem::ofStartItem($line->startItem),
                    $line->ledgerLine !== null => MoneyItem::ofLine($line->ledgerLine),
                    default => throw new LogicException("Row {$line->id} of bank match {$line->bank_match_id} names nothing in the books."),
                };
            }
        }

        return $books;
    }

    /** @return array{0: int, 1: int, 2: int} the count, the page asked for as far as there is one, and the last page */
    private static function paged(int $count, int $page): array
    {
        $last = max(1, (int) ceil($count / self::PER_PAGE));

        return [$count, min(max(1, $page), $last), $last];
    }
}
