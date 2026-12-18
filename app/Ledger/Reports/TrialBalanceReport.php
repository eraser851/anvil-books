<?php

namespace App\Ledger\Reports;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Models\LedgerAccount;

/**
 * A trial balance, as TrialBalance worked it out. Each row: the account (null
 * only for retained earnings worked out with no account holding the role),
 * its code and name, the Debit and the Credit (one of them zero), and whether
 * it is worked out rather than posted.
 */
final readonly class TrialBalanceReport
{
    /**
     * @param  list<array{account: LedgerAccount|null, code: string|null, name: string, debit: Money, credit: Money, worked_out: bool}>  $rows
     * @param  array{posted: Money, earlier_years: Money, total: Money, this_year: Money, year_start: string}  $retainedEarnings
     */
    public function __construct(
        public string $date,
        public string $yearStart,
        public array $rows,
        public Money $debitTotal,
        public Money $creditTotal,
        public array $retainedEarnings,
    ) {}

    /** Debits equal credits. */
    public function balances(): bool
    {
        return $this->debitTotal->equals($this->creditTotal);
    }

    /** Code, account, debit, credit, and "worked out" on retained earnings; then the totals. */
    public function csv(): string
    {
        $csv = new CsvWriter(['Code', 'Account', 'Debit', 'Credit', 'Note']);

        foreach ($this->rows as $row) {
            $csv->row([
                $row['code'],
                $row['name'],
                $row['debit']->isZero() ? null : $row['debit'],
                $row['credit']->isZero() ? null : $row['credit'],
                $row['worked_out'] ? 'Worked out: includes earlier years\' net income' : null,
            ]);
        }

        return $csv->row([null, 'Totals', $this->debitTotal, $this->creditTotal, null])->contents();
    }
}
