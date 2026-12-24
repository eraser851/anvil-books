<?php

namespace App\Banking;

use App\Models\BankMatchLine;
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
 * It only reads, plainly. A writer asks it once it holds the ledger.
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
    public function standing(string $column, array $ids): array
    {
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
    public function attempts(array|Builder $bankLines): array
    {
        return $bankLines === [] ? [] : BankMatchLine::query()->whereIn(self::BANK_LINE, $bankLines)->whereHas('match.removal')
            ->toBase()->groupBy(self::BANK_LINE)->selectRaw(self::BANK_LINE.', count(*) as many')
            ->pluck('many', self::BANK_LINE)->map(static fn (mixed $value): int => (int) $value)->all();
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
