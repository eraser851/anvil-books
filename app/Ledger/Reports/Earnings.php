<?php

namespace App\Ledger\Reports;

use Anvil\Core\Money;
use App\Ledger\Balances;
use App\Ledger\Dates;
use App\Ledger\FiscalYear;
use App\Models\LedgerAccount;
use Illuminate\Support\Collection;

/**
 * What the reports share: the chart, and retained earnings worked out (the
 * framework plan's F10; no closing entry is ever written). On any date,
 * retained earnings are what is posted to the account with the retained
 * earnings role plus the net income of every earlier fiscal year, and "net
 * income this year" is the fiscal year's to the date. The amounts here are
 * plain amounts on the credit side: a profit above zero, a loss below.
 */
final class Earnings
{
    public function __construct(
        private readonly Balances $balances,
        private readonly FiscalYear $fiscalYear,
    ) {}

    /**
     * @return array{posted: Money, earlier_years: Money, total: Money, this_year: Money, year_start: string}
     */
    public function on(string $date): array
    {
        $yearStart = $this->fiscalYear->start($this->fiscalYear->of(Dates::require($date)));
        $role = $this->roleAccount('retained_earnings');
        $posted = $role === null ? Money::zero() : ($this->balances->asOf($date)[$role->id] ?? Money::zero())->negated();
        $earlier = $this->balances->netIncome('0001-01-01', Dates::addDays($yearStart, -1));

        return [
            'posted' => $posted,
            'earlier_years' => $earlier,
            'total' => $posted->plus($earlier),
            'this_year' => $this->balances->netIncome($yearStart, $date),
            'year_start' => $yearStart,
        ];
    }

    /** The first day of the fiscal year a date falls in. */
    public function yearStart(string $date): string
    {
        return $this->fiscalYear->start($this->fiscalYear->of(Dates::require($date)));
    }

    public function roleAccount(string $role): ?LedgerAccount
    {
        return LedgerAccount::query()->where('role', $role)->first();
    }

    /**
     * Every account, by id, in code order.
     *
     * @return Collection<int, LedgerAccount>
     */
    public static function accounts(): Collection
    {
        return LedgerAccount::query()->orderBy('code')->get()->keyBy('id');
    }

    /** Whether an account's balance restarts each fiscal year (income and expense). */
    public static function restartsEachYear(LedgerAccount $account): bool
    {
        return in_array($account->type, ['income', 'expense'], true);
    }

    /** A signed balance (plus a debit) as shown on the account's own side: above zero on its side, below on the other. */
    public static function onItsSide(LedgerAccount $account, Money $signed): Money
    {
        return $account->normalSide() === 'debit' ? $signed : $signed->negated();
    }
}
