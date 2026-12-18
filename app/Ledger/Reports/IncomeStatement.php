<?php

namespace App\Ledger\Reports;

use Anvil\Core\Money;
use App\Ledger\Balances;
use App\Ledger\Dates;

/**
 * The income statement from one date to another, both included (the
 * framework plan's section H): income, cost of sales, gross profit (income
 * less cost of sales), expenses, other income, other expenses, and net
 * income. Each account with an amount in the period, in code order, by its
 * subtype. Amounts are on the account's type's side (income as a credit,
 * expense as a debit); below zero is the other side, in brackets, and a loss
 * is a net income below zero. It reads the period's own lines, whatever was
 * closed: closing a year moves nothing out of its accounts.
 *
 * showsGrossProfit is whether the chart has a cost of sales account, so a
 * business that has none is not shown a gross profit equal to its income.
 */
final class IncomeStatement
{
    /** The statement's parts: subtype => its name. */
    public const PARTS = [
        'income' => 'Income',
        'cost_of_sales' => 'Cost of sales',
        'expense' => 'Expenses',
        'other_income' => 'Other income',
        'other_expense' => 'Other expenses',
    ];

    public function __construct(private readonly Balances $balances) {}

    /** @throws \InvalidArgumentException a date that is not one, or a range that ends before it starts */
    public function between(string $from, string $to): IncomeStatementReport
    {
        Dates::require($from);
        Dates::require($to);

        if ($to < $from) {
            throw new \InvalidArgumentException("The period ends ({$to}) before it starts ({$from}).");
        }

        $period = $this->balances->between($from, $to);
        $accounts = Earnings::accounts();
        $parts = array_fill_keys(array_keys(self::PARTS), ['rows' => [], 'total' => Money::zero()]);

        foreach ($accounts as $id => $account) {
            if (! isset($parts[$account->subtype]) || ! in_array($account->type, ['income', 'expense'], true)) {
                continue;
            }

            $amount = $period[$id] ?? Money::zero();

            if ($amount->isZero()) {
                continue;
            }

            $shown = $account->type === 'income' ? $amount->negated() : $amount;
            $parts[$account->subtype]['rows'][] = ['account' => $account, 'amount' => $shown];
            $parts[$account->subtype]['total'] = $parts[$account->subtype]['total']->plus($shown);
        }

        $gross = $parts['income']['total']->minus($parts['cost_of_sales']['total']);
        $net = $gross->minus($parts['expense']['total'])->plus($parts['other_income']['total'])->minus($parts['other_expense']['total']);
        $showsGross = $accounts->contains(static fn ($account): bool => $account->subtype === 'cost_of_sales');

        return new IncomeStatementReport($from, $to, $parts, $gross, $net, $showsGross);
    }
}
