<?php

namespace App\Ledger\Reports;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Models\LedgerAccount;

/**
 * An income statement, as IncomeStatement worked it out. $parts: "income",
 * "cost_of_sales", "expense", "other_income" and "other_expense", each with
 * its rows (account, amount on its side) and its total.
 */
final readonly class IncomeStatementReport
{
    /**
     * @param  array<string, array{rows: list<array{account: LedgerAccount, amount: Money}>, total: Money}>  $parts
     */
    public function __construct(
        public string $from,
        public string $to,
        public array $parts,
        public Money $grossProfit,
        public Money $netIncome,
        public bool $showsGrossProfit,
    ) {}

    /** Section, code, account, amount, with each part's total and the results; a bracketed amount is below zero. */
    public function csv(): string
    {
        $csv = new CsvWriter(['Section', 'Code', 'Account', 'Amount']);

        foreach (IncomeStatement::PARTS as $part => $name) {
            foreach ($this->parts[$part]['rows'] as $row) {
                $csv->row([$name, $row['account']->code, $row['account']->name, $row['amount']]);
            }

            $csv->row([$name, null, 'Total '.mb_strtolower($name), $this->parts[$part]['total']]);

            if ($part === 'cost_of_sales' && $this->showsGrossProfit) {
                $csv->row([null, null, 'Gross profit', $this->grossProfit]);
            }
        }

        return $csv->row([null, null, 'Net income', $this->netIncome])->contents();
    }
}
