<?php

namespace App\Ledger\Reports;

use Anvil\Core\Money;
use App\Ledger\Balances;
use App\Ledger\Dates;
use App\Models\LedgerAccount;

/**
 * The trial balance on a date (the framework plan's section H): every account
 * with a balance, in a Debit or a Credit column, in code order, and the two
 * totals, which are equal when the ledger is whole. Balance sheet accounts
 * count every line to the date; income and expense accounts count from the
 * start of the date's fiscal year; the account with the retained earnings
 * role shows what is posted to it plus the net income of every earlier
 * fiscal year, marked "worked out" when that part is not zero (no closing
 * entry is written). If no account holds the role and there is such income,
 * the row has no account and is named "Retained earnings (worked out)".
 *
 * A date before the books start gives no rows; a date in a closed year reads
 * as any other. Worked out from the lines every time.
 */
final class TrialBalance
{
    public function __construct(
        private readonly Balances $balances,
        private readonly Earnings $earnings,
    ) {}

    public function on(string $date): TrialBalanceReport
    {
        Dates::require($date);
        $accounts = Earnings::accounts();
        $earnings = $this->earnings->on($date);
        $all = $this->balances->asOf($date);
        $year = $this->balances->between($earnings['year_start'], $date);
        $retained = $this->earnings->roleAccount('retained_earnings');

        $rows = [];
        $debits = Money::zero();
        $credits = Money::zero();

        $add = static function (?LedgerAccount $account, ?string $code, string $name, Money $balance, bool $workedOut) use (&$rows, &$debits, &$credits): void {
            if ($balance->isZero()) {
                return;
            }

            $rows[] = [
                'account' => $account,
                'code' => $code,
                'name' => $name,
                'debit' => $balance->isPositive() ? $balance : Money::zero(),
                'credit' => $balance->isNegative() ? $balance->negated() : Money::zero(),
                'worked_out' => $workedOut,
            ];

            $balance->isPositive() ? $debits = $debits->plus($balance) : $credits = $credits->minus($balance);
        };

        foreach ($accounts as $id => $account) {
            $balance = Earnings::restartsEachYear($account) ? ($year[$id] ?? Money::zero()) : ($all[$id] ?? Money::zero());
            $isRetained = $retained !== null && $retained->id === $id;

            if ($isRetained) {
                // Earlier years' profit is a credit to retained earnings.
                $balance = $balance->minus($earnings['earlier_years']);
            }

            $add($account, $account->code, $account->name, $balance, $isRetained && ! $earnings['earlier_years']->isZero());
        }

        if ($retained === null) {
            $add(null, null, 'Retained earnings (worked out)', $earnings['earlier_years']->negated(), true);
        }

        return new TrialBalanceReport($date, $earnings['year_start'], $rows, $debits, $credits, $earnings);
    }
}
