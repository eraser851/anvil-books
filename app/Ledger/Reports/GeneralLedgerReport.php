<?php

namespace App\Ledger\Reports;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Models\LedgerAccount;

/**
 * A general ledger, as GeneralLedger worked it out: one ledger per account,
 * each with its balance before, its lines and its balance after, signed as
 * the lines are (plus a debit).
 */
final readonly class GeneralLedgerReport
{
    /**
     * @param  list<array{account: LedgerAccount, balance_before: Money, lines: list<array{date: string, entry_id: int, number: string, memo: string, line_memo: string|null, contact_id: int|null, contact: string|null, debit: Money, credit: Money, balance: Money, year_start: bool}>, balance_after: Money}>  $ledgers
     */
    public function __construct(
        public string $from,
        public string $to,
        public array $ledgers,
    ) {}

    /**
     * One row per line, after a "Balance before" row and before a "Balance
     * after" row for each account. Balances are on the account's own side:
     * a balance on the other side is below zero.
     */
    public function csv(): string
    {
        $csv = new CsvWriter(['Code', 'Account', 'Date', 'Number', 'Memo', 'Line memo', 'Contact', 'Debit', 'Credit', 'Balance']);

        foreach ($this->ledgers as $ledger) {
            $account = $ledger['account'];
            $csv->row([$account->code, $account->name, $this->from, null, 'Balance before', null, null, null, null, Earnings::onItsSide($account, $ledger['balance_before'])]);

            foreach ($ledger['lines'] as $line) {
                $csv->row([
                    $account->code,
                    $account->name,
                    $line['date'],
                    $line['number'],
                    $line['memo'],
                    $line['line_memo'],
                    $line['contact'],
                    $line['debit']->isZero() ? null : $line['debit'],
                    $line['credit']->isZero() ? null : $line['credit'],
                    Earnings::onItsSide($account, $line['balance']),
                ]);
            }

            $csv->row([$account->code, $account->name, $this->to, null, 'Balance after', null, null, null, null, Earnings::onItsSide($account, $ledger['balance_after'])]);
        }

        return $csv->contents();
    }
}
