<?php

namespace App\Banking;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Models\BankImport;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankMatchLine;
use App\Models\BankStart;
use App\Models\BankStartItem;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use App\Models\Reconciliation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Rows;
use LogicException;

/**
 * Statements worked out from the rows (the bank import plan's section I): one
 * being worked on, a finished one's report, and which are finished. Nothing is
 * kept of a statement being worked on: its matches are, and the end date and
 * the closing balance are the form's.
 *
 * What is outstanding and what straddles is ruling R1's, with R13a's groups:
 *
 *  - Outstanding: a line in the books, not settled at the bank start and dated
 *    by the end date, that no match holds which has a bank line dated by then.
 *    A start's item stands for its money line. A match of lines in the books
 *    alone takes its lines off when all are dated by the end date.
 *  - Straddling: for each match with a bank line dated by the end date, its
 *    bank lines dated by then less its lines in the books dated by then.
 *  - An entry and its reversal, both outstanding, are nothing together and are
 *    left out together (section I); the total is the same either way.
 *
 * A finished statement is read at its own marks: entries up to its last entry
 * id, and groups of lines in the books alone up to its last match id. Matches
 * with a bank line in it are locked and none can be added, so its report says
 * the same whenever it is read, whatever was recorded, matched, voided or
 * returned since.
 *
 * It only reads, plainly. Reconciliations asks it with the ledger held.
 */
final class StatementReading
{
    public function __construct(
        private readonly BankStartReading $starts,
        private readonly BankLineReading $lines,
        private readonly BankMatchReading $matches,
    ) {}

    /** The statement of an account up to a day after its start, as everything stands now. */
    public function upTo(BankStart $start, string $end, ?int $closing): BankStatement
    {
        return $this->work($start, $end, $closing, (int) LedgerEntry::query()->max('id'), (int) BankMatch::query()->max('id'), null);
    }

    /**
     * A finished statement's report, worked again from the rows. Null for one that was undone: its matches may have been
     * taken off since, so only its own row still says what it was.
     */
    public function report(Reconciliation $statement): ?BankStatement
    {
        if ($statement->undo()->exists()) {
            return null;
        }

        $start = $this->starts->standing($statement->account_id) ?? throw new LogicException("Statement {$statement->id} stands on an account with no bank start.");

        return $this->work($start, Dates::plain($statement->end_date), $statement->closing_minor, $statement->last_entry_id, $statement->last_match_id, $statement);
    }

    /** The account's last finished statement that stands, the only one that can be undone, or null. */
    public function latest(int $accountId): ?Reconciliation
    {
        return $this->finished($accountId)->orderByDesc('end_date')->first();
    }

    /**
     * Every statement the account ever finished, newest first, each with its undo if it has one.
     *
     * @return list<Reconciliation>
     */
    public function all(int $accountId): array
    {
        return array_values(Reconciliation::query()->with('undo')->where('account_id', $accountId)->orderByDesc('id')->get()->all());
    }

    /**
     * Each account with a bank start that stands, by code, with the day it is reconciled through (null when it has no
     * finished statement): what Home and the page that closes the books say.
     *
     * @return list<array{account: LedgerAccount, started: string, reconciled_through: string|null}>
     */
    public function accounts(): array
    {
        $ends = Reconciliation::query()->whereDoesntHave('undo')->toBase()->groupBy('account_id')->selectRaw('account_id, max(end_date) as last_end')->pluck('last_end', 'account_id')->all();
        $starts = BankStart::query()->with('account')->whereDoesntHave('removal')->get()->sortBy(static fn (BankStart $start): string => (string) $start->account?->code, SORT_STRING);

        return array_values($starts->map(static fn (BankStart $start): array => [
            'account' => $start->account ?? throw new LogicException("Bank start {$start->id} has no account."),
            'started' => Dates::plain($start->start_date),
            'reconciled_through' => isset($ends[$start->account_id]) ? Dates::plain((string) $ends[$start->account_id]) : null,
        ])->all());
    }

    /**
     * The newest balance a file of the bank's gave for the account, to be shown beside the form's boxes and never filled
     * in. Null when no file gave one for a day that a next statement can end on.
     *
     * @return array{date: string, minor: int, file: string|null}|null
     */
    public function offered(BankStart $start): ?array
    {
        $after = $this->lines->reconciledThrough($start->account_id) ?? Dates::plain($start->start_date);
        $import = $this->balancesGiven($start->account_id)->where('bank_balance_date', '>', $after)->orderByDesc('bank_balance_date')->orderByDesc('id')->first();

        return $import === null ? null : ['date' => Dates::plain((string) $import->bank_balance_date), 'minor' => (int) $import->bank_balance_minor, 'file' => $import->file_name];
    }

    private function work(BankStart $start, string $end, ?int $closing, int $lastEntry, int $lastMatch, ?Reconciliation $finished): BankStatement
    {
        $account = LedgerAccount::query()->findOrFail($start->account_id);
        $previous = $this->finished($account->id)->where('end_date', '<', $end)->max('end_date');
        $previous = $previous === null ? null : Dates::plain((string) $previous);
        $before = $previous ?? Dates::plain($start->start_date);

        $opening = Money::ofMinor($start->bank_minor)->plus(Money::ofMinor((string) $this->lines->counting($start)->where('line_date', '<=', $before)->sum('amount_minor')))->minor();
        $lines = $this->linesOf($start, $before, $end, $opening);
        $shown = self::shownBy($account->id, $end);
        [$outstanding, $undone] = $this->outstanding($start, $end, $lastEntry, $shown, $this->alone($account->id, $end, $lastMatch));

        return new BankStatement(
            account: $account,
            start: $start,
            previousEnd: $previous,
            endDate: $end,
            opening: $opening,
            closing: $closing,
            comesTo: $lines === [] ? $opening : $lines[count($lines) - 1]->balance,
            books: Money::ofMinor((string) BankStartReading::linesWhenGiven($account->id, $end, $lastEntry)->sum('amount_minor'))->minor(),
            bankLineCount: $this->lines->counting($start)->where('line_date', '<=', $end)->count(),
            lines: $lines,
            outstanding: $outstanding,
            undone: $undone,
            straddling: self::straddling($end, $shown),
            bankSays: $this->balancesGiven($account->id)->where('bank_balance_date', '>', $before)->where('bank_balance_date', '<=', $end)->orderBy('id')->get()
                ->mapWithKeys(static fn (BankImport $import): array => [Dates::plain((string) $import->bank_balance_date) => (int) $import->bank_balance_minor])->all(),
            lastEntryId: $lastEntry,
            lastMatchId: $lastMatch,
            finished: $finished,
            recordedSince: $finished === null ? [] : self::items(LedgerLine::query()->with('entry')->where('account_id', $account->id)->where('entry_date', '<=', $end)->where('entry_id', '>', $lastEntry)->orderBy('id')->get()),
        );
    }

    /** @return Builder<Reconciliation> */
    private function finished(int $accountId): Builder
    {
        return Reconciliation::query()->where('account_id', $accountId)->whereDoesntHave('undo');
    }

    /** @return Builder<BankImport> the account's imports that stand and carry a balance of the bank's */
    private function balancesGiven(int $accountId): Builder
    {
        return BankImport::query()->where('account_id', $accountId)->whereDoesntHave('removal')->whereNotNull('bank_balance_minor')->whereNotNull('bank_balance_date');
    }

    /** @return list<StatementLine> the bank lines after one day and up to another, by date, each with its match */
    private function linesOf(BankStart $start, string $after, string $end, int $opening): array
    {
        $rows = $this->lines->counting($start)->where('line_date', '>', $after)->where('line_date', '<=', $end)->orderBy('line_date')->orderBy('id')->get();
        $held = [];

        foreach ($rows->modelKeys() === [] ? [] : array_chunk($rows->modelKeys(), 500) as $ids) {
            $held += $this->matches->standing(BankMatchReading::BANK_LINE, $ids);
        }

        $books = [];

        foreach (array_chunk(array_values(array_unique($held)), 500) as $ids) {
            foreach (self::matchLines($ids)->whereNull('bank_line_id')->get() as $line) {
                $books[$line->bank_match_id][] = self::bookSide($line);
            }
        }

        $balance = Money::ofMinor($opening);
        $lines = [];

        foreach ($rows as $row) {
            /** @var BankLine $row */
            $balance = $balance->plus($row->amount());
            $match = $held[$row->id] ?? null;
            $lines[] = new StatementLine($row->id, Dates::plain($row->line_date), $row->description, $row->check_number, $row->amount_minor, $balance->minor(), $match, $books[$match ?? 0] ?? []);
        }

        return $lines;
    }

    /** @return Builder<BankMatchLine> the standing matches the bank shows by a day: those with a bank line dated by it */
    private static function shownBy(int $accountId, string $end): Builder
    {
        return BankMatchLine::query()->select('bank_match_lines.bank_match_id')
            ->join('bank_lines', 'bank_lines.id', '=', 'bank_match_lines.bank_line_id')
            ->where('bank_lines.account_id', $accountId)
            ->where('bank_lines.line_date', '<=', $end)
            ->whereNotExists(static fn (Rows $removal): Rows => $removal->from('bank_match_removals')->whereColumn('bank_match_removals.bank_match_id', 'bank_match_lines.bank_match_id'));
    }

    /**
     * The standing matches of lines in the books alone, made by a mark, whose lines are all dated by a day (R13a).
     *
     * @return list<int>
     */
    private function alone(int $accountId, string $end, int $lastMatch): array
    {
        return array_values(BankMatch::query()->where('account_id', $accountId)->where('id', '<=', $lastMatch)->whereDoesntHave('removal')
            ->whereDoesntHave('lines', static fn (Builder $line): Builder => $line->whereNotNull('bank_line_id'))
            ->with(['lines.ledgerLine', 'lines.startItem.ledgerLine'])->orderBy('id')->get()
            ->filter(static fn (BankMatch $match): bool => $match->lines->every(static fn (BankMatchLine $line): bool => self::bookSide($line)->date <= $end))
            ->modelKeys());
    }

    /**
     * @param  Builder<BankMatchLine>  $shown
     * @param  list<int>  $alone
     * @return array{0: list<MoneyItem>, 1: list<MoneyItem>} what is outstanding, and the entries left out with their reversals; each by date, the start's items first on a day
     */
    private function outstanding(BankStart $start, string $end, int $lastEntry, Builder $shown, array $alone): array
    {
        /** @param BankMatchReading::MONEY_LINE|BankMatchReading::START_ITEM $column */
        $explained = static fn (string $column): Builder => BankMatchLine::query()->select($column)->whereNotNull($column)
            ->where(static fn (Builder $match): Builder => $match->whereIn('bank_match_id', $shown->clone())->orWhereIn('bank_match_id', $alone));

        $items = BankStartItem::query()->with('ledgerLine.entry')->where('bank_start_id', $start->id)->whereNotIn('id', $explained(BankMatchReading::START_ITEM))->orderBy('id')->get()
            ->map(static fn (BankStartItem $item): MoneyItem => MoneyItem::ofStartItem($item))->all();
        $lines = self::items($this->starts->openLines($start)->with('entry')
            ->where('ledger_lines.entry_date', '<=', $end)->where('ledger_lines.entry_id', '<=', $lastEntry)
            ->whereNotIn('ledger_lines.id', $explained(BankMatchReading::MONEY_LINE))->orderBy('ledger_lines.id')->get());
        $open = [...array_values($items), ...$lines];

        // A stable sort: on one day the items stay first, then the lines as they were posted.
        usort($open, static fn (MoneyItem $a, MoneyItem $b): int => strcmp($a->date, $b->date));

        return self::withoutTheUndone($open);
    }

    /**
     * An entry's line and the line of its reversal that turns it round, both here, leave together.
     *
     * @param  list<MoneyItem>  $open
     * @return array{0: list<MoneyItem>, 1: list<MoneyItem>}
     */
    private static function withoutTheUndone(array $open): array
    {
        $places = [];

        foreach ($open as $place => $item) {
            if ($item->line !== null) {
                $places["{$item->line->entry_id}|{$item->line->line_no}"] = $place;
            }
        }

        // In the order they were posted, so that of an entry, its reversal and the reversal of that, the first two leave.
        $reversals = array_filter($open, static fn (MoneyItem $item): bool => $item->line?->entry->reverses_entry_id !== null);
        uasort($reversals, static fn (MoneyItem $a, MoneyItem $b): int => $a->ledgerLineId <=> $b->ledgerLineId);
        $gone = [];

        foreach ($reversals as $place => $item) {
            $of = $places["{$item->line?->entry->reverses_entry_id}|{$item->line?->line_no}"] ?? null;

            if ($of !== null && ! isset($gone[$of]) && ! isset($gone[$place]) && $open[$of]->amountMinor === -$item->amountMinor) {
                $gone[$of] = $gone[$place] = true;
            }
        }

        return [array_values(array_diff_key($open, $gone)), array_values(array_intersect_key($open, $gone))];
    }

    /**
     * @param  Builder<BankMatchLine>  $shown
     * @return list<StraddlingMatch> by match
     */
    private static function straddling(string $end, Builder $shown): array
    {
        $across = BankMatchLine::query()->whereIn('bank_match_id', $shown->clone())
            ->where(static fn (Builder $line): Builder => $line
                ->whereHas('bankLine', static fn (Builder $bank): Builder => $bank->where('line_date', '>', $end))
                ->orWhereHas('ledgerLine', static fn (Builder $money): Builder => $money->where('entry_date', '>', $end)))
            ->distinct()->pluck('bank_match_id')->map(static fn (mixed $id): int => (int) $id)->all();
        $found = [];

        foreach (self::matchLines(array_values($across))->with('bankLine')->get()->groupBy('bank_match_id') as $match => $lines) {
            $bank = $books = [];
            $amount = Money::zero();

            foreach ($lines as $line) {
                /** @var BankMatchLine $line */
                if ($line->bankLine !== null) {
                    $bank[] = $line->bankLine;
                    $amount = Dates::plain($line->bankLine->line_date) <= $end ? $amount->plus($line->amount()) : $amount;
                } else {
                    $books[] = $item = self::bookSide($line);
                    $amount = $item->date <= $end ? $amount->minus($line->amount()) : $amount;
                }
            }

            // Two pairs matched as one, one pair on each side of the day: it explains nothing.
            if (! $amount->isZero()) {
                $found[] = new StraddlingMatch((int) $match, $bank, $books, $amount->minor());
            }
        }

        return $found;
    }

    /**
     * @param  list<int>  $matches
     * @return Builder<BankMatchLine>
     */
    private static function matchLines(array $matches): Builder
    {
        return BankMatchLine::query()->with(['ledgerLine.entry', 'startItem.ledgerLine.entry'])->whereIn('bank_match_id', $matches)->orderBy('bank_match_id')->orderBy('id');
    }

    /** A match's row in the books: a money line, or an item of the bank start. */
    private static function bookSide(BankMatchLine $line): MoneyItem
    {
        return match (true) {
            $line->startItem !== null => MoneyItem::ofStartItem($line->startItem),
            $line->ledgerLine !== null => MoneyItem::ofLine($line->ledgerLine),
            default => throw new LogicException("Row {$line->id} of bank match {$line->bank_match_id} names nothing in the books."),
        };
    }

    /**
     * @param  iterable<LedgerLine>  $lines
     * @return list<MoneyItem>
     */
    private static function items(iterable $lines): array
    {
        $items = [];

        foreach ($lines as $line) {
            $items[] = MoneyItem::ofLine($line);
        }

        return $items;
    }
}
