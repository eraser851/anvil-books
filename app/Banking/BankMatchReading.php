<?php

namespace App\Banking;

use App\Models\BankMatch;
use App\Models\BankMatchLine;
use App\Models\BankMatchRemoval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as Rows;

/**
 * Which lines are in a match that stands, and how often a bank line's match
 * was taken off (the bank import plan's section E; R11), asked in one place by
 * matching and by its suggestions.
 *
 * A line is a bank line, a money line or an item of the bank start, named here
 * by the column of bank_match_lines that holds it. A match stands until it is
 * taken off; its rows stay after that and hold nothing.
 *
 * It only reads, plainly unless told otherwise. A writer asks it once it holds
 * the ledger. One that may have read something plainly before it waited for
 * the ledger asks with $locked: on MySQL its plain reads would show the rows as
 * they were then, and only a locking one shows the newest. Every writer of
 * these rows holds the ledger, so such a read never waits for one of them.
 */
final class BankMatchReading
{
    public const BANK_LINE = 'bank_line_id';

    public const MONEY_LINE = 'ledger_line_id';

    public const START_ITEM = 'start_item_id';

    /**
     * Of these lines, the ones a standing match holds: the line's id => the match's.
     *
     * @param  self::BANK_LINE|self::MONEY_LINE|self::START_ITEM  $column
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    public function standing(string $column, array $ids, bool $locked = false): array
    {
        if ($locked) {
            // Each table with its own lock: a locking read's inner query would still read plainly.
            $matches = $ids === [] ? [] : BankMatchLine::query()->whereIn($column, $ids)->orderBy('id')->sharedLock()
                ->pluck('bank_match_id', 'id')->map(static fn (mixed $value): int => (int) $value)->all();
            $off = self::takenOff(array_values(array_unique($matches)));
            $standing = array_keys(array_diff($matches, $off));

            return $standing === [] ? [] : BankMatchLine::query()->whereKey($standing)->sharedLock()
                ->pluck('bank_match_id', $column)->map(static fn (mixed $value): int => (int) $value)->all();
        }

        return $ids === [] ? [] : BankMatchLine::query()->whereIn($column, $ids)->whereDoesntHave('match.removal')
            ->pluck('bank_match_id', $column)->map(static fn (mixed $value): int => (int) $value)->all();
    }

    /**
     * How many matches of each bank line were taken off: its attempt, which every form that acts on it carries (R11).
     * A line with none is left out.
     *
     * @param  list<int>|Builder<covariant Model>  $bankLines  ids, or a query that selects them
     * @return array<int, int>
     */
    public function attempts(array|Builder $bankLines, bool $locked = false): array
    {
        if ($locked && $bankLines !== []) {
            $rows = BankMatchLine::query()->whereIn(self::BANK_LINE, $bankLines)->orderBy('id')->sharedLock()->get([self::BANK_LINE, 'bank_match_id']);
            $off = self::takenOff(array_values(array_unique($rows->map(static fn (BankMatchLine $row): int => $row->bank_match_id)->all())));

            return array_count_values($rows->whereIn('bank_match_id', $off)->map(static fn (BankMatchLine $row): int => (int) $row->bank_line_id)->all());
        }

        return $bankLines === [] ? [] : BankMatchLine::query()->whereIn(self::BANK_LINE, $bankLines)->whereHas('match.removal')
            ->toBase()->groupBy(self::BANK_LINE)->selectRaw(self::BANK_LINE.', count(*) as many')
            ->pluck('many', self::BANK_LINE)->map(static fn (mixed $value): int => (int) $value)->all();
    }

    /**
     * The rules whose suggestion for each bank line was recorded and then taken off: they are never offered for that line
     * again. A line with none is left out.
     *
     * @param  list<int>|Builder<covariant Model>  $bankLines  ids, or a query that selects them
     * @return array<int, list<int>>
     */
    public function rulesTakenOff(array|Builder $bankLines, bool $locked = false): array
    {
        if ($bankLines === []) {
            return [];
        }

        $rows = BankMatchLine::query()->whereIn(self::BANK_LINE, $bankLines);

        if ($locked) {
            // Each table with its own lock, as standing() says.
            $of = $rows->orderBy('id')->sharedLock()->pluck(self::BANK_LINE, 'bank_match_id')->all();
            $rules = $of === [] ? [] : BankMatch::query()->whereKey(self::takenOff(array_keys($of)))->whereNotNull('rule_id')->orderBy('id')->sharedLock()->pluck('rule_id', 'id')->all();
            $found = array_map(static fn (int $match, mixed $rule): array => [(int) $of[$match], (int) $rule], array_keys($rules), $rules);
        } else {
            $found = $rows->join('bank_matches', 'bank_matches.id', '=', 'bank_match_lines.bank_match_id')
                ->whereNotNull('bank_matches.rule_id')->whereHas('match.removal')->orderBy('bank_matches.id')->toBase()
                ->get([self::BANK_LINE, 'bank_matches.rule_id'])->map(static fn (object $row): array => [(int) $row->bank_line_id, (int) $row->rule_id])->all();
        }

        $undone = [];

        foreach ($found as [$line, $rule]) {
            $undone[$line][] = $rule;
        }

        return $undone;
    }

    /**
     * Of these matches, the ones that were taken off (a shared lock).
     *
     * @param  list<int>  $matches
     * @return list<int>
     */
    private static function takenOff(array $matches): array
    {
        return $matches === [] ? [] : BankMatchRemoval::query()->whereIn('bank_match_id', $matches)->orderBy('id')->sharedLock()
            ->pluck('bank_match_id')->map(static fn (mixed $value): int => (int) $value)->all();
    }

    /**
     * Keep only the rows no standing match holds.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  self::BANK_LINE|self::MONEY_LINE|self::START_ITEM  $column
     * @return Builder<T>
     */
    public function unmatched(Builder $query, string $column): Builder
    {
        return $query->whereNotExists(static function (Rows $match) use ($query, $column): void {
            $match->from('bank_match_lines')
                ->whereColumn("bank_match_lines.{$column}", $query->getModel()->getQualifiedKeyName())
                ->whereNotExists(static fn (Rows $removal): Rows => $removal->from('bank_match_removals')
                    ->whereColumn('bank_match_removals.bank_match_id', 'bank_match_lines.bank_match_id'));
        });
    }
}
