<?php

namespace App\Http\Banking;

use App\Banking\BankStatement;
use App\Banking\StatementLine;
use App\Banking\StraddlingMatch;
use App\Http\Books\Figures;
use App\Http\Sales\Settling;
use App\Models\LedgerAccount;

/**
 * How a statement's figures are said (mockups/books-0.9, reconcile-work to
 * reconcile-report). The figures are App\Banking\BankStatement's, with the
 * ledger's sign; a card's balances are said as what is owed, so what is added
 * to one is turned round with them. No rule lives here.
 *
 * @phpstan-type Sum array{term: string, note: string|null, amount: string}
 */
final class StatementWords
{
    /**
     * From the books' balance to the bank's, a row each, and what they come to.
     *
     * @return array{rows: list<Sum>, total: Sum}
     */
    public static function sums(BankStatement $statement, bool $listed = true): array
    {
        $account = $statement->account;
        $below = $listed ? ', listed below' : '';
        $rows = [['term' => 'The books\' balance on '.Figures::words($statement->endDate), 'note' => null, 'amount' => BankPages::balance($account, $statement->books)]];
        $outstanding = count($statement->outstanding);

        if ($outstanding > 0) {
            $rows[] = [
                'term' => BankPages::isCard($account) ? 'Leave out what is outstanding' : 'Add back what is outstanding',
                'note' => "{$outstanding} in the books that the bank has not shown: ".Settling::plain($statement->outstandingTotal()).$below,
                'amount' => self::added($account, -$statement->outstandingTotal()),
            ];
        }

        if ($statement->straddling !== []) {
            $rows[] = [
                'term' => 'On the other side of the end date',
                'note' => count($statement->straddling).' matched, with one side after it'.$below,
                'amount' => self::added($account, $statement->straddlingTotal()),
            ];
        }

        if ($statement->unmatched() !== []) {
            $rows[] = ['term' => 'The bank\'s lines not matched yet', 'note' => count($statement->unmatched()).', listed above', 'amount' => self::added($account, $statement->unmatchedTotal())];
        }

        return ['rows' => $rows, 'total' => [
            'term' => $statement->difference() === 0 ? 'The statement\'s closing balance' : 'What the bank\'s lines come to',
            'note' => null, 'amount' => BankPages::balance($account, $statement->comesTo),
        ]];
    }

    /** "+245.00", "−12.00": what is added to a balance as its statement prints it. */
    private static function added(LedgerAccount $account, int $minor): string
    {
        $minor = BankPages::isCard($account) ? -$minor : $minor;

        return ($minor > 0 ? '+' : '').Settling::plain($minor);
    }

    /** "They come to 3,754.21: $7.50 more than 3,746.71"; a card's "$7.50 less than", by what is owed. */
    public static function difference(BankStatement $statement): string
    {
        $apart = BankPages::isCard($statement->account) ? -(int) $statement->difference() : (int) $statement->difference();

        return sprintf('They come to %s: %s %s than %s', BankPages::balance($statement->account, $statement->comesTo), Settling::words(abs($apart)), $apart > 0 ? 'more' : 'less', BankPages::balance($statement->account, (int) $statement->closing));
    }

    /**
     * What a line would look like that explains the difference: missing here, or here twice.
     *
     * @return array{missing: string, twice: string}
     */
    public static function lookFor(BankStatement $statement): array
    {
        $difference = (int) $statement->difference();
        $amount = Settling::plain(abs($difference));

        return ['missing' => ucfirst(self::way($statement->account, -$difference))." of {$amount}", 'twice' => ucfirst(self::way($statement->account, $difference))." of {$amount}"];
    }

    private static function way(LedgerAccount $account, int $minor): string
    {
        return BankPages::isCard($account) ? ($minor < 0 ? 'a charge' : 'a payment or refund') : BankPages::direction($account, $minor);
    }

    /**
     * The days a file of the bank's gives a balance for, beside ours, and the first on which the two part.
     *
     * A file taken during a day gives the balance of that moment: it is then our balance after an earlier line of the
     * day, and the day is "partway". That may be all there is to it, or a line may be here twice, so such a day is the
     * first apart only when no other is, and it is never the last that agreed. When it is the first apart, the last
     * that agreed is the last before it: a day that agrees later is not where to start looking.
     *
     * @return array{days: list<array{date: string, balance: int, bank: int, apart: int, partway: bool}>, agreed: string|null, parted: string|null}
     */
    public static function days(BankStatement $statement): array
    {
        $days = [];
        $agreed = $parted = $partway = $beforePartway = null;

        foreach ($statement->days() as $day) {
            if ($day['bank'] === null || $day['apart'] === null) {
                continue;
            }

            $earlier = $day['apart'] !== 0 && array_filter($statement->lines, static fn (StatementLine $line): bool => $line->date === $day['date'] && $line->balance === $day['bank']) !== [];
            $days[] = ['date' => $day['date'], 'balance' => $day['balance'], 'bank' => $day['bank'], 'apart' => $day['apart'], 'partway' => $earlier];

            if ($earlier && $partway === null) {
                $beforePartway = $agreed;
            }

            match (true) {
                $earlier => $partway ??= $day['date'],
                $day['apart'] !== 0 => $parted ??= $day['date'],
                $parted === null => $agreed = $day['date'],
                default => null,
            };
        }

        return ['days' => $days, 'agreed' => $parted === null && $partway !== null ? $beforePartway : $agreed, 'parted' => $parted ?? $partway];
    }

    /**
     * What the lists of a statement are called in the books and where each opens, by their places in them.
     *
     * @return array{outstanding: list<array{name: string, url: string|null, words: string, date: string, amount: int}>, lines: list<list<array{name: string, url: string|null, words: string, date: string, amount: int}>>, straddling: list<list<array{name: string, url: string|null, words: string, date: string, amount: int}>>}
     */
    public static function inTheBooks(BankStatement $statement): array
    {
        return [
            'outstanding' => array_values(BankPages::inTheBooks($statement->outstanding)),
            'lines' => BankPages::inTheBooksOfEach(array_map(static fn (StatementLine $line): array => ['books' => $line->books], $statement->lines)),
            'straddling' => BankPages::inTheBooksOfEach(array_map(static fn (StraddlingMatch $match): array => ['books' => $match->books], $statement->straddling)),
        ];
    }
}
