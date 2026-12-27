<?php

namespace App\Expenses;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Models\LedgerAccount;

/**
 * Home's figures of money out (the expenses plan's section J), for a day:
 *
 *  - money out this month and last month: the calendar month of the day and
 *    the one before, each whole, and each the expenses list's total for the
 *    same dates (refunds lower it, void documents count nothing; payments of
 *    bills are in it, and a vendor's credit refunded lowers it; bills,
 *    transfers and journal entries are not money out);
 *  - what each card is owed on the day (CardAccounts).
 *
 * Nothing counts missing receipts here: the list's filter finds them.
 */
final class MoneyOut
{
    public function __construct(private readonly CardAccounts $cards) {}

    /**
     * @return array{
     *     date: string,
     *     this_month: array{from: string, to: string, total: Money},
     *     last_month: array{from: string, to: string, total: Money},
     *     cards: list<array{account: LedgerAccount, owed: Money}>,
     * }
     */
    public function on(string $date): array
    {
        $thisMonth = self::month($date);

        return [
            'date' => $date,
            'this_month' => $thisMonth,
            'last_month' => self::month(Dates::addDays($thisMonth['from'], -1)),
            'cards' => $this->cards->on($date),
        ];
    }

    /** @return array{from: string, to: string, total: Money} the month a day is in */
    private static function month(string $date): array
    {
        $from = substr(Dates::require($date), 0, 7).'-01';
        $to = Dates::monthEnd($date);

        return ['from' => $from, 'to' => $to, 'total' => ExpenseRows::total(new ExpenseFilter($from, $to))];
    }
}
