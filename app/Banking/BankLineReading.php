<?php

namespace App\Banking;

use App\Ledger\Dates;
use App\Models\BankImportRemoval;
use App\Models\BankLine;
use App\Models\BankMatch;
use App\Models\BankMatchLine;
use App\Models\BankStart;
use App\Models\Reconciliation;
use App\Models\ReconciliationUndo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The bank's lines of an account as they count now, and what a new line is to
 * them (the bank import plan's section D; R4, R6 and R9), asked in one place
 * by the import, matching and the statements; and which finished statement
 * holds a day or a match.
 *
 * A line stands while its import does, and a file is sorted against every line
 * that stands. Fewer of them count: a start taken off and a later one given
 * leaves the lines between the two where they are, and those still say
 * "already here", but are never offered for matching and are in no statement
 * (R27). So matching and the statements ask counting(), never standing().
 *
 * It only reads, plainly unless told otherwise: with $locked, the rows that
 * decide are read with a shared lock, as BankMatchReading says. A writer asks
 * it once it holds the ledger.
 */
final class BankLineReading
{
    /** How many values one query looks up. */
    private const CHUNK = 500;

    /**
     * The account's bank lines whose import was not taken off, on whichever side of the bank start: what a file's lines
     * are compared with. For matching and the statements, ask counting().
     *
     * @return Builder<BankLine>
     */
    public function standing(int $accountId): Builder
    {
        return BankLine::query()->where('account_id', $accountId)->whereDoesntHave('import.removal');
    }

    /**
     * The lines that count under a start, which are the ones to match and to put in a statement: those that stand and are
     * dated after it (R27).
     *
     * @return Builder<BankLine>
     */
    public function counting(BankStart $start): Builder
    {
        return $this->standing($start->account_id)->where('line_date', '>', $start->start_date);
    }

    /**
     * Of these lines, the ones that count under a start.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function countingOf(BankStart $start, array $ids, bool $locked = false): array
    {
        if (! $locked) {
            return $this->counting($start)->whereIn('id', $ids)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        }

        $lines = BankLine::query()->whereIn('id', $ids)->orderBy('id')->sharedLock()->get()
            ->filter(static fn (BankLine $line): bool => $line->account_id === $start->account_id && Dates::plain($line->line_date) > Dates::plain($start->start_date));
        $off = $lines->isEmpty() ? [] : BankImportRemoval::query()->whereIn('bank_import_id', $lines->pluck('bank_import_id')->unique()->values()->all())->orderBy('id')->sharedLock()->pluck('bank_import_id')->all();

        return array_values($lines->reject(static fn (BankLine $line): bool => in_array($line->bank_import_id, $off))->map(static fn (BankLine $line): int => $line->id)->all());
    }

    /**
     * The lines that stand and are dated on or before a start, brought in under an earlier one. They are kept and do not count.
     *
     * @return Builder<BankLine>
     */
    public function leftBehind(BankStart $start): Builder
    {
        return $this->standing($start->account_id)->where('line_date', '<=', $start->start_date);
    }

    /** The end date of the account's last finished statement that stands, or null. */
    public function reconciledThrough(int $accountId, bool $locked = false): ?string
    {
        $ends = self::ends(Reconciliation::query()->where('account_id', $accountId), $locked);

        return $ends === [] ? null : max($ends);
    }

    /**
     * The end date of the finished statement that a day is on, or null when it is on none: the first of the account's
     * that ends on or after it. Later ones begin where that one ends.
     */
    public function reconciledOn(int $accountId, string $date, bool $locked = false): ?string
    {
        return self::firstEnd(Reconciliation::query()->where('account_id', $accountId)->where('end_date', '>=', $date), $locked);
    }

    /**
     * The end date of the finished statement that a match of lines in the books alone is locked with, or null (R13a):
     * the first that stands, ends on or after the last of the match's lines, and was finished when the match was made
     * already, by the last match id it keeps.
     */
    public function reconciledOver(int $accountId, string $lastLine, int $matchId, bool $locked = false): ?string
    {
        return self::firstEnd(Reconciliation::query()->where('account_id', $accountId)->where('end_date', '>=', $lastLine)->where('last_match_id', '>=', $matchId), $locked);
    }

    /**
     * The end date of the finished statement that holds a match that stands, or null when none does (T17): the one the
     * first of its bank lines is on; or, for lines in the books alone, reconciledOver(). It reads the finished statements
     * and nothing else of a reconciliation's.
     */
    public function reconciledWith(BankMatch $match, bool $locked = false): ?string
    {
        $lock = static fn (Builder|Relation $query) => $locked ? $query->sharedLock() : $query;
        $lines = $lock(BankMatchLine::query()->where('bank_match_id', $match->id)->orderBy('id'))
            ->with(['ledgerLine' => $lock, 'startItem' => $lock, 'startItem.ledgerLine' => $lock])->get();
        $bank = $lines->pluck('bank_line_id')->filter()->values()->all();

        if ($bank !== []) {
            $first = $lock(BankLine::query()->whereIn('id', $bank)->orderBy('line_date')->orderBy('id'))->value('line_date');

            return $this->reconciledOn($match->account_id, Dates::plain((string) $first), $locked);
        }

        // Lines in the books alone have no bank line's date to go by (R13a).
        $dates = $lines->map(static fn (BankMatchLine $line): string => $line->startItem !== null ? MoneyItem::ofStartItem($line->startItem)->date : Dates::plain((string) $line->ledgerLine?->entry_date));

        return $this->reconciledOver($match->account_id, (string) $dates->max(), $match->id, $locked);
    }

    /** @param Builder<Reconciliation> $statements */
    private static function firstEnd(Builder $statements, bool $locked): ?string
    {
        $ends = self::ends($statements, $locked);

        return $ends === [] ? null : min($ends);
    }

    /**
     * The end dates of those of the statements that were not undone.
     *
     * @param  Builder<Reconciliation>  $statements
     * @return array<int, string>
     */
    private static function ends(Builder $statements, bool $locked): array
    {
        if ($locked) {
            $ends = $statements->orderBy('id')->sharedLock()->pluck('end_date', 'id')->all();
            $undone = $ends === [] ? [] : ReconciliationUndo::query()->whereIn('reconciliation_id', array_keys($ends))->orderBy('id')->sharedLock()->pluck('reconciliation_id')->all();
            $ends = array_diff_key($ends, array_flip($undone));
        } else {
            $ends = $statements->whereDoesntHave('undo')->pluck('end_date', 'id')->all();
        }

        return array_map(static fn (mixed $end): string => Dates::plain((string) $end), $ends);
    }

    /**
     * The lines of an import that are in a match that stands.
     *
     * @return Builder<BankMatchLine>
     */
    public function matchedLines(int $importId): Builder
    {
        return BankMatchLine::query()
            ->whereIn('bank_line_id', BankLine::query()->select('id')->where('bank_import_id', $importId))
            ->whereDoesntHave('match.removal');
    }

    /**
     * Which group each line of a file is in, in the file's order.
     *
     * Lines alike are counted: of N in the file and M here, the first M are
     * already here. Look-alikes are not counted; each line is judged alone,
     * but never against a line here that the file has itself (R26).
     *
     * @param  list<IncomingLine>  $lines
     * @return list<SortedLine>
     */
    public function sort(BankStart $start, array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        $through = $this->reconciledThrough($start->account_id);
        $dates = array_map(static fn (IncomingLine $line): string => $line->date, $lines);
        $inFile = array_count_values(array_map(static fn (IncomingLine $line): string => $line->identity, $lines));
        [$held, $alike] = $this->hereBetween($start->account_id, min($dates), max($dates), $inFile);
        $idsHere = $this->whereIdsWereUsed($start->account_id, $lines);
        $seen = [];
        $idsSeen = [];
        $sorted = [];

        foreach ($lines as $line) {
            $id = $line->fitid === null ? null : 'id:'.mb_strtolower($line->fitid, 'UTF-8');
            $repeated = $id !== null && isset($idsSeen[$id]);
            $usedElsewhere = $id !== null && array_diff_key($idsHere[$id] ?? [], [$line->dayAndAmount() => true]) !== [];
            $idsSeen[$id ?? ''] = true;

            $count = $held[$line->identity] ?? 0;
            $seen[$line->identity] = ($seen[$line->identity] ?? 0) + 1;
            $here = $seen[$line->identity] <= $count;

            $shut = match (true) {
                $line->date <= $start->start_date => LineGroup::BeforeStart,
                $through !== null && $line->date <= $through => LineGroup::Reconciled,
                default => null,
            };
            $like = $here || $shut !== null ? [] : self::like($line, $alike[$line->dayAndAmount()] ?? []);

            $sorted[] = new SortedLine(
                $line,
                match (true) {
                    $here => LineGroup::AlreadyHere,
                    $shut !== null => $shut,
                    $like !== [] => LineGroup::LooksAlike,
                    default => LineGroup::New,
                },
                ! $here && ($repeated || $usedElsewhere) ? SortedLine::ID_USED_BEFORE : null,
                $like,
                $count,
                $shut,
            );
        }

        return $sorted;
    }

    /**
     * The next ordinal of each identity: after the largest ever used on the account, on imports taken off too.
     *
     * @param  list<string>  $identities
     * @return array<string, int>
     */
    public function nextOrdinals(int $accountId, array $identities): array
    {
        $next = array_fill_keys($identities, 1);

        foreach (array_chunk(array_keys($next), self::CHUNK) as $some) {
            $largest = BankLine::query()->toBase()->where('account_id', $accountId)->whereIn('identity', array_map(strval(...), $some))
                ->groupBy('identity')->selectRaw('identity, max(ordinal) as largest')->get();

            foreach ($largest as $row) {
                $next[(string) $row->identity] = (int) $row->largest + 1;
            }
        }

        return $next;
    }

    /**
     * The standing lines dated in the file's span: how many there are of each identity, and which a line of the file may
     * look like, by day and amount. Of N lines alike in the file, the first N here are the file's own, and no other line's
     * likeness (R26): two real lines of one day and amount both come in from files that overlap.
     *
     * @param  array<string, int>  $inFile  how many lines of each identity the file has
     * @return array{0: array<string, int>, 1: array<string, list<array{id: int, has_id: bool, words: string}>>}
     */
    private function hereBetween(int $accountId, string $first, string $last, array $inFile): array
    {
        $held = [];
        $alike = [];
        $rows = $this->standing($accountId)->toBase()->whereBetween('line_date', [$first, $last])->orderBy('id')
            ->get(['id', 'line_date', 'amount_minor', 'description', 'fitid', 'identity']);

        foreach ($rows as $row) {
            $held[(string) $row->identity] = ($held[(string) $row->identity] ?? 0) + 1;

            if ($held[(string) $row->identity] <= ($inFile[(string) $row->identity] ?? 0)) {
                continue;
            }

            $alike[substr((string) $row->line_date, 0, 10)."|{$row->amount_minor}"][] = [
                'id' => (int) $row->id, 'has_id' => $row->fitid !== null, 'words' => IncomingLine::words((string) $row->description),
            ];
        }

        return [$held, $alike];
    }

    /**
     * Where the file's bank ids are on the account already: for each, without case, the days and amounts.
     *
     * The ids are compared here and not in the query: SQLite tells upper case from lower, and the servers' collations
     * take some other letters for the same one.
     *
     * @param  list<IncomingLine>  $lines
     * @return array<string, array<string, true>>
     */
    private function whereIdsWereUsed(int $accountId, array $lines): array
    {
        $asked = [];

        foreach ($lines as $line) {
            if ($line->fitid !== null) {
                $asked['id:'.mb_strtolower($line->fitid, 'UTF-8')] = true;
            }
        }

        if ($asked === []) {
            return [];
        }

        $used = [];

        foreach ($this->standing($accountId)->toBase()->whereNotNull('fitid')->select(['line_date', 'amount_minor', 'fitid'])->cursor() as $row) {
            $id = 'id:'.mb_strtolower((string) $row->fitid, 'UTF-8');

            if (isset($asked[$id])) {
                $used[$id][substr((string) $row->line_date, 0, 10)."|{$row->amount_minor}"] = true;
            }
        }

        return $used;
    }

    /**
     * @param  list<array{id: int, has_id: bool, words: string}>  $sameDayAndAmount
     * @return list<int>
     */
    private static function like(IncomingLine $line, array $sameDayAndAmount): array
    {
        $words = IncomingLine::words($line->description);

        return array_column(array_filter($sameDayAndAmount, static fn (array $here): bool => $here['has_id'] !== ($line->fitid !== null) || $here['words'] !== $words), 'id');
    }
}
