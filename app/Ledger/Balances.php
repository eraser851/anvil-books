<?php

namespace App\Ledger;

use Anvil\Core\Money;
use App\Models\LedgerAccount;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Sums of the ledger's lines, worked out from the lines every time (nothing
 * stores a running balance). Only what the year close needs is here: an
 * account's balance, the net income of a range, and the trial balance's two
 * totals with retained earnings worked out (F10). The reports (section H) are
 * a later step and will build on this.
 *
 * Every sum is read through Money (SQLite returns an integer, MySQL and
 * MariaDB a decimal string), never as a float. A balance is signed as the
 * lines are: plus a debit, minus a credit.
 */
final class Balances
{
    public function __construct(private readonly FiscalYear $fiscalYear) {}

    /**
     * Every account's balance from all lines dated on or before a date, by account id.
     *
     * @return array<int, Money>
     */
    public function asOf(string $date): array
    {
        return $this->sums(DB::table('ledger_lines')->where('entry_date', '<=', Dates::require($date)));
    }

    /**
     * Every account's movement between two dates, both included, by account id.
     *
     * @return array<int, Money>
     */
    public function between(string $from, string $to): array
    {
        return $this->sums(DB::table('ledger_lines')->where('entry_date', '>=', Dates::require($from))->where('entry_date', '<=', Dates::require($to)));
    }

    /** Net income between two dates: income less expenses, plus a profit. */
    public function netIncome(string $from, string $to): Money
    {
        $sum = DB::table('ledger_lines')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')
            ->whereIn('ledger_accounts.type', ['income', 'expense'])
            ->where('ledger_lines.entry_date', '>=', Dates::require($from))
            ->where('ledger_lines.entry_date', '<=', Dates::require($to))
            ->sum('ledger_lines.amount_minor');

        // Income is a credit (minus), so the profit is the sum turned around.
        return Money::ofMinor((string) $sum)->negated();
    }

    /**
     * The trial balance as of a date, as the plan's section H reads it:
     * balance sheet accounts from every line to the date, income and expense
     * accounts for the fiscal year to the date, and the retained earnings
     * account with the net income of every earlier fiscal year added (F10; no
     * closing entry is written). By account id, signed; accounts at zero left out.
     *
     * @return array<int, Money>
     */
    public function trialBalance(string $asOf): array
    {
        $year = $this->fiscalYear->of($asOf);
        $yearStart = $this->fiscalYear->start($year);
        $types = LedgerAccount::query()->pluck('type', 'id')->all();
        $roles = LedgerAccount::query()->whereNotNull('role')->pluck('id', 'role')->all();

        $balances = [];

        foreach ($this->asOf($asOf) as $id => $balance) {
            if (! in_array($types[$id] ?? null, ['income', 'expense'], true)) {
                $balances[$id] = $balance;
            }
        }

        foreach ($this->between($yearStart, $asOf) as $id => $balance) {
            if (in_array($types[$id] ?? null, ['income', 'expense'], true)) {
                $balances[$id] = $balance;
            }
        }

        $earlier = $this->netIncome('0001-01-01', Dates::addDays($yearStart, -1));

        if (! $earlier->isZero()) {
            $retained = $roles['retained_earnings'] ?? null;

            if ($retained === null) {
                throw new \LogicException('No account has the retained earnings role, so earlier years\' net income has nowhere to show.');
            }

            // Earlier profit is a credit to retained earnings.
            $balances[$retained] = ($balances[$retained] ?? Money::zero())->minus($earlier);
        }

        return array_filter($balances, static fn (Money $balance): bool => ! $balance->isZero());
    }

    /**
     * The trial balance's debit and credit totals as of a date, both as plain
     * amounts (the credits without their minus).
     *
     * @return array{debits: Money, credits: Money}
     */
    public function trialBalanceTotals(string $asOf): array
    {
        $debits = Money::zero();
        $credits = Money::zero();

        foreach ($this->trialBalance($asOf) as $balance) {
            if ($balance->isPositive()) {
                $debits = $debits->plus($balance);
            } else {
                $credits = $credits->minus($balance);
            }
        }

        return ['debits' => $debits, 'credits' => $credits];
    }

    /**
     * @return array<int, Money>
     */
    private function sums(Builder $query): array
    {
        $balances = [];

        foreach ($query->select('account_id', DB::raw('SUM(amount_minor) AS total'))->groupBy('account_id')->get() as $row) {
            $balances[(int) $row->account_id] = Money::ofMinor((string) $row->total);
        }

        ksort($balances);

        return $balances;
    }
}
