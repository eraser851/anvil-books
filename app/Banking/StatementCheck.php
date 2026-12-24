<?php

namespace App\Banking;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Ledger\LedgerFault;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The finished statements' part of BankCheck, reading the rows themselves and
 * working ruling R1 out on its own, not through StatementReading. For every
 * statement that stands:
 *
 *  - it is of an account with a bank start, and ends after it
 *    (bank_statement_start);
 *  - the account's statements go forward: each ends after the one finished
 *    before it (bank_statement_order);
 *  - every bank line up to its end is matched, and there are as many as it
 *    says (bank_statement_lines);
 *  - the start's balance and those lines are its closing balance, and the
 *    books' balance, what was outstanding and what straddled the end date are
 *    what the rows give at its marks, with the counts (bank_statement_unequal);
 *  - its marks fit: no entry and no match later than the last there is, never
 *    earlier than the statement's before, and nothing in it matched, or
 *    posted, after it was finished (bank_statement_marks).
 *
 * And for every statement, undone or not: the closing balance is the books'
 * less what was outstanding plus what straddled (bank_statement_unequal). Of an
 * undo: it says why, and no later statement of the account stood then
 * (bank_statement_undo).
 *
 * It only reads. An account's lines are read once, however many statements it has.
 */
final class StatementCheck
{
    public const START = 'bank_statement_start';

    public const ORDER = 'bank_statement_order';

    public const LINES = 'bank_statement_lines';

    public const UNEQUAL = 'bank_statement_unequal';

    public const MARKS = 'bank_statement_marks';

    public const UNDO = 'bank_statement_undo';

    /** @return list<LedgerFault> */
    public function run(): array
    {
        $faults = [];
        $all = DB::table('reconciliations')->leftJoin('ledger_accounts', 'ledger_accounts.id', '=', 'reconciliations.account_id')
            ->leftJoin('reconciliation_undos', 'reconciliation_undos.reconciliation_id', '=', 'reconciliations.id')
            ->orderBy('reconciliations.id')
            ->get(['reconciliations.*', 'ledger_accounts.code', 'ledger_accounts.name', 'reconciliation_undos.id as undo', 'reconciliation_undos.reason as undo_reason', 'reconciliation_undos.undone_at']);

        foreach ($all as $statement) {
            $comesTo = (int) $statement->book_minor - (int) $statement->outstanding_minor + (int) $statement->straddling_minor;

            if ($comesTo !== (int) $statement->closing_minor) {
                $faults[] = new LedgerFault(self::UNEQUAL, sprintf('%s: the books\' balance less what was outstanding, plus what straddled its end, is %s, not its closing balance of %s.', self::called($statement), self::money($comesTo), self::money((int) $statement->closing_minor)));
            }

            if ($statement->undo !== null) {
                array_push($faults, ...self::undo($statement, $all->where('account_id', $statement->account_id)->all()));
            }
        }

        foreach ($all->whereNull('undo')->groupBy('account_id') as $account => $statements) {
            array_push($faults, ...$this->account((int) $account, array_values($statements->all())));
        }

        return $faults;
    }

    /** How many finished statements stand, for the command's last line. */
    public function count(): int
    {
        return DB::table('reconciliations')->whereNotExists(static fn (Builder $undo): Builder => $undo->from('reconciliation_undos')->whereColumn('reconciliation_undos.reconciliation_id', 'reconciliations.id'))->count();
    }

    /**
     * @param  array<array-key, object>  $statements  every one of the account
     * @return list<LedgerFault>
     */
    private static function undo(object $undone, array $statements): array
    {
        $faults = [];

        if (trim((string) $undone->undo_reason) === '') {
            $faults[] = new LedgerFault(self::UNDO, self::called($undone).' was undone with no reason.');
        }

        foreach ($statements as $later) {
            // It ended later, was finished before the undo, and was not undone before it. The times are to the second, so one of the same second is not named.
            if (Dates::plain((string) $later->end_date) > Dates::plain((string) $undone->end_date) && (string) $later->finished_at < (string) $undone->undone_at
                && ($later->undo === null || (int) $later->undo > (int) $undone->undo)) {
                $faults[] = new LedgerFault(self::UNDO, sprintf('%s was undone while %s stood. Only the latest is undone.', self::called($undone), lcfirst(self::called($later))));
            }
        }

        return $faults;
    }

    /**
     * @param  list<object>  $statements  the account's that stand, in the order they were finished
     * @return list<LedgerFault>
     */
    private function account(int $account, array $statements): array
    {
        $start = DB::table('bank_starts')->where('account_id', $account)
            ->whereNotExists(static fn (Builder $off): Builder => $off->from('bank_start_removals')->whereColumn('bank_start_removals.bank_start_id', 'bank_starts.id'))->orderByDesc('id')->first();

        if ($start === null) {
            return array_map(static fn (object $statement): LedgerFault => new LedgerFault(self::START, self::called($statement).' stands on an account with no bank start.'), $statements);
        }

        $faults = [];
        $started = Dates::plain((string) $start->start_date);
        $matches = $this->matches($account);
        $bank = $this->bank($account, $started, $matches);
        [$books, $open] = $this->books($account, $start, $started, $matches);
        $last = ['entry' => (int) DB::table('ledger_entries')->max('id'), 'match' => (int) DB::table('bank_matches')->max('id')];
        $before = null;

        foreach ($statements as $statement) {
            $name = self::called($statement);
            $end = Dates::plain((string) $statement->end_date);
            $entries = (int) $statement->last_entry_id;
            $matched = (int) $statement->last_match_id;

            if ($end <= $started) {
                $faults[] = new LedgerFault(self::START, "{$name} does not end after the bank start of {$started}.");
            }

            if ($before !== null && $end <= Dates::plain((string) $before->end_date)) {
                $faults[] = new LedgerFault(self::ORDER, sprintf('%s was finished after %s, but does not end after it.', $name, lcfirst(self::called($before))));
            }

            $why = match (true) {
                $entries > $last['entry'], $matched > $last['match'] => 'keeps a last entry or a last match that is not there yet',
                $before !== null && ($entries < (int) $before->last_entry_id || $matched < (int) $before->last_match_id) => 'keeps an earlier last entry or last match than the statement before it',
                default => null,
            };
            $before = $statement;

            // What the bank had by the end.
            [$sum, $many, $unmatched] = [Money::ofMinor((string) $start->bank_minor), 0, 0];

            foreach ($bank as [$date, $amount, $match]) {
                if ($date <= $end) {
                    $sum = $sum->plus(Money::ofMinor($amount));
                    $many++;
                    $unmatched += $match === null ? 1 : 0;
                }
            }

            // What explains it, by R1 and R13a; and what the bank showed by the end but the marks do not reach.
            $explained = [];
            [$straddling, $straddlingCount] = [Money::zero(), 0];

            foreach ($matches as $id => $match) {
                if ($match['first'] !== null && $match['first'] <= $end) {
                    $explained[$id] = true;
                    $apart = Money::zero();

                    foreach ($match['rows'] as [$date, $amount, $entry, $isBank]) {
                        $apart = $date > $end ? $apart : ($isBank ? $apart->plus(Money::ofMinor($amount)) : $apart->minus(Money::ofMinor($amount)));
                        $why ??= $entry > $entries ? "has a line matched to entry {$entry}, posted after it was finished" : null;
                    }

                    $why ??= $id > $matched ? "has a line in bank match {$id}, made after it was finished" : null;
                    $straddling = $straddling->plus($apart);
                    $straddlingCount += $apart->isZero() ? 0 : 1;
                } elseif ($match['first'] === null && $id <= $matched && $match['last'] <= $end) {
                    $explained[$id] = true;
                }
            }

            if ($why !== null) {
                $faults[] = new LedgerFault(self::MARKS, "{$name} {$why}.");
            }

            $balance = Money::zero();

            foreach ($books as [$date, $amount, $entry]) {
                $balance = $date <= $end && $entry <= $entries ? $balance->plus(Money::ofMinor($amount)) : $balance;
            }

            [$outstanding, $outstandingCount] = self::outstanding(array_filter($open, static fn (array $line): bool => $line['date'] <= $end && $line['entry'] <= $entries && ! isset($explained[$line['match'] ?? 0])));

            if ($unmatched > 0) {
                $faults[] = new LedgerFault(self::LINES, sprintf('%s: %d of the bank\'s lines up to its end %s not matched.', $name, $unmatched, $unmatched === 1 ? 'is' : 'are'));
            }

            $figures = [
                [self::LINES, 'bank line', $many, (int) $statement->bank_line_count, false],
                [self::UNEQUAL, 'the bank start\'s balance and the bank\'s lines come to', $sum->minor(), (int) $statement->closing_minor, true],
                [self::UNEQUAL, 'the books\' balance is', $balance->minor(), (int) $statement->book_minor, true],
                [self::UNEQUAL, 'what is outstanding adds up to', $outstanding->minor(), (int) $statement->outstanding_minor, true],
                [self::UNEQUAL, 'what straddles its end adds up to', $straddling->minor(), (int) $statement->straddling_minor, true],
                [self::UNEQUAL, 'outstanding line', $outstandingCount, (int) $statement->outstanding_count, false],
                [self::UNEQUAL, 'match that straddles its end', $straddlingCount, (int) $statement->straddling_count, false],
            ];

            foreach ($figures as [$code, $what, $is, $says, $amount]) {
                if ($is !== $says) {
                    $faults[] = new LedgerFault($code, $amount
                        ? sprintf('%s: %s %s, but it says %s.', $name, $what, self::money($is), self::money($says))
                        : sprintf('%s: the count of each %s is %d, but it says %d.', $name, $what, $is, $says));
                }
            }
        }

        return $faults;
    }

    /**
     * The account's standing matches: the first of a match's bank lines' dates (null with none), the last date of any
     * row, and each row as [date, amount, entry, whether it is the bank's].
     *
     * @return array<int, array{first: string|null, last: string, rows: list<array{string, int, int, bool}>, bank: list<int>, money: list<int>, items: list<int>}>
     */
    private function matches(int $account): array
    {
        $matches = [];
        $rows = DB::table('bank_match_lines')->join('bank_matches', 'bank_matches.id', '=', 'bank_match_lines.bank_match_id')
            ->leftJoin('bank_lines', 'bank_lines.id', '=', 'bank_match_lines.bank_line_id')
            ->leftJoin('bank_start_items', 'bank_start_items.id', '=', 'bank_match_lines.start_item_id')
            ->leftJoin('ledger_lines', 'ledger_lines.id', '=', DB::raw('coalesce(bank_match_lines.ledger_line_id, bank_start_items.ledger_line_id)'))
            ->where('bank_matches.account_id', $account)
            ->whereNotExists(static fn (Builder $off): Builder => $off->from('bank_match_removals')->whereColumn('bank_match_removals.bank_match_id', 'bank_matches.id'))
            ->orderBy('bank_match_lines.bank_match_id')->orderBy('bank_match_lines.id')
            ->get(['bank_match_lines.*', 'bank_lines.line_date', 'ledger_lines.entry_date', 'ledger_lines.entry_id', 'bank_start_items.old_date']);

        foreach ($rows as $row) {
            $isBank = $row->bank_line_id !== null;
            $date = Dates::plain((string) ($isBank ? $row->line_date : $row->entry_date ?? $row->old_date));
            $match = $matches[(int) $row->bank_match_id] ?? ['first' => null, 'last' => $date, 'rows' => [], 'bank' => [], 'money' => [], 'items' => []];
            $match['first'] = $isBank ? min($match['first'] ?? $date, $date) : $match['first'];
            $match['last'] = max($match['last'], $date);
            $match['rows'][] = [$date, (int) $row->amount_minor, (int) $row->entry_id, $isBank];

            if ($isBank) {
                $match['bank'][] = (int) $row->bank_line_id;
            } elseif ($row->ledger_line_id !== null) {
                $match['money'][] = (int) $row->ledger_line_id;
            } else {
                $match['items'][] = (int) $row->start_item_id;
            }

            $matches[(int) $row->bank_match_id] = $match;
        }

        return $matches;
    }

    /**
     * @param  array<int, array{first: string|null, last: string, rows: list<array{string, int, int, bool}>, bank: list<int>, money: list<int>, items: list<int>}>  $matches
     * @return list<array{string, int, int|null}> the bank lines that count: date, amount, match
     */
    private function bank(int $account, string $started, array $matches): array
    {
        $held = self::held($matches, 'bank');

        return array_values(DB::table('bank_lines')->where('account_id', $account)->where('line_date', '>', $started)
            ->whereNotExists(static fn (Builder $off): Builder => $off->from('bank_import_removals')->whereColumn('bank_import_removals.bank_import_id', 'bank_lines.bank_import_id'))
            ->get(['id', 'line_date', 'amount_minor'])
            ->map(static fn (object $line): array => [Dates::plain((string) $line->line_date), (int) $line->amount_minor, $held[(int) $line->id] ?? null])->all());
    }

    /**
     * Every money line of the account, as [date, amount, entry]; and those the start leaves open, its items among them.
     *
     * @param  array<int, array{first: string|null, last: string, rows: list<array{string, int, int, bool}>, bank: list<int>, money: list<int>, items: list<int>}>  $matches
     * @return array{0: list<array{string, int, int}>, 1: list<array{date: string, amount: int, entry: int, line: int, reverses: int|null, match: int|null}>}
     */
    private function books(int $account, object $start, string $started, array $matches): array
    {
        [$byLine, $byItem] = [self::held($matches, 'money'), self::held($matches, 'items')];
        $items = DB::table('bank_start_items')->where('bank_start_id', $start->id)->get(['id', 'ledger_line_id', 'old_date', 'amount_minor']);
        $ticked = $items->whereNotNull('ledger_line_id')->pluck('id', 'ledger_line_id')->all();
        $books = $open = [];

        foreach ($items->whereNull('ledger_line_id') as $old) {
            $open[] = ['date' => Dates::plain((string) $old->old_date), 'amount' => (int) $old->amount_minor, 'entry' => 0, 'line' => 0, 'reverses' => null, 'match' => $byItem[(int) $old->id] ?? null];
        }

        $lines = DB::table('ledger_lines')->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')->where('ledger_lines.account_id', $account)
            ->orderBy('ledger_lines.id')->select(['ledger_lines.id', 'ledger_lines.line_no', 'ledger_lines.entry_id', 'ledger_lines.entry_date', 'ledger_lines.amount_minor', 'ledger_entries.reverses_entry_id']);

        foreach ($lines->cursor() as $line) {
            [$date, $entry, $item] = [Dates::plain((string) $line->entry_date), (int) $line->entry_id, $ticked[$line->id] ?? null];
            $books[] = [$date, (int) $line->amount_minor, $entry];

            if ($item !== null || $date > $started || $entry > (int) $start->last_entry_id) {
                $open[] = [
                    'date' => $date, 'amount' => (int) $line->amount_minor, 'entry' => $entry, 'line' => (int) $line->line_no,
                    'reverses' => $line->reverses_entry_id === null ? null : (int) $line->reverses_entry_id, 'match' => $item !== null ? $byItem[(int) $item] ?? null : $byLine[(int) $line->id] ?? null,
                ];
            }
        }

        return [$books, $open];
    }

    /**
     * What is left of the open lines once each entry and its reversal are left out together.
     *
     * @param  array<int, array{date: string, amount: int, entry: int, line: int, reverses: int|null, match: int|null}>  $lines  in the order they were posted
     * @return array{0: Money, 1: int}
     */
    private static function outstanding(array $lines): array
    {
        $left = [];

        foreach ($lines as $line) {
            $of = "{$line['reverses']}|{$line['line']}";

            if ($line['reverses'] !== null && ($left[$of] ?? null) === -$line['amount']) {
                unset($left[$of]);
            } elseif ($line['entry'] === 0) {
                $left[] = $line['amount'];
            } else {
                $left["{$line['entry']}|{$line['line']}"] = $line['amount'];
            }
        }

        return [Money::sum(array_map(static fn (int $amount): Money => Money::ofMinor($amount), $left)), count($left)];
    }

    /**
     * @param  array<int, array{first: string|null, last: string, rows: list<array{string, int, int, bool}>, bank: list<int>, money: list<int>, items: list<int>}>  $matches
     * @param  'bank'|'money'|'items'  $side
     * @return array<int, int> each line => its match
     */
    private static function held(array $matches, string $side): array
    {
        $held = [];

        foreach ($matches as $id => $match) {
            $held += array_fill_keys($match[$side], $id);
        }

        return $held;
    }

    private static function called(object $statement): string
    {
        return sprintf('The statement of %s %s to %s (%d)', $statement->code, $statement->name, Dates::plain((string) $statement->end_date), $statement->id);
    }

    private static function money(int $minor): string
    {
        return Money::ofMinor($minor)->format();
    }
}
