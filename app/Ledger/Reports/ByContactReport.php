<?php

namespace App\Ledger\Reports;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Models\LedgerAccount;

/**
 * Receivables and payables by contact, as ByContact worked them out. Each
 * side names its account (null when no account holds the role), its rows and
 * its total.
 */
final readonly class ByContactReport
{
    /**
     * @param  array{account: LedgerAccount|null, rows: list<array{contact_id: int|null, contact: string, amount: Money}>, total: Money}  $receivables
     * @param  array{account: LedgerAccount|null, rows: list<array{contact_id: int|null, contact: string, amount: Money}>, total: Money}  $payables
     */
    public function __construct(
        public string $date,
        public array $receivables,
        public array $payables,
    ) {}

    /** Side, contact, amount, and each side's total with its account; a bracketed amount is below zero. */
    public function csv(): string
    {
        $csv = new CsvWriter(['Side', 'Contact', 'Amount']);

        foreach (['Owed to you' => $this->receivables, 'You owe' => $this->payables] as $side => $part) {
            foreach ($part['rows'] as $row) {
                $csv->row([$side, $row['contact'], $row['amount']]);
            }

            $csv->row([$side, $part['account'] === null ? 'Total' : "Total, {$part['account']->code} {$part['account']->name}", $part['total']]);
        }

        return $csv->contents();
    }
}
