<?php

namespace App\Invoicing;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Ledger\Dates;
use App\Models\LedgerAccount;

/**
 * Receivables and their aging on a date, as Receivables worked them out:
 * plain figures a page prints without arithmetic. Money in whole cents; a
 * customer's credit is a minus in its own column (the page writes it in
 * brackets).
 *
 *  - customers: per customer, its buckets, its credit, its total, what the
 *    ledger's receivables hold for it and the difference (zero when they
 *    agree);
 *  - invoices: each open invoice and its age;
 *  - totals, and beside them the ledger's receivables on the date and the
 *    difference (the plan's invariant: zero);
 *  - the line above the table: owed to you (the total: open invoices less
 *    credits), overdue (the open balances past their due date, and how many
 *    invoices), credits (credit held, as a plain amount).
 */
final readonly class AgingReport
{
    /**
     * @param  list<array{key: string, label: string}>  $buckets
     * @param  list<array{contact_id: int, customer: string, buckets: array<string, int>, credit_minor: int, total_minor: int, receivables_minor: int, difference_minor: int}>  $customers
     * @param  list<array<string, mixed>>  $invoices  as Receivables::invoicesOn() gives them, open ones only
     * @param  array{buckets: array<string, int>, credit_minor: int, total_minor: int}  $totals
     */
    public function __construct(
        public string $date,
        public array $buckets,
        public array $customers,
        public array $invoices,
        public array $totals,
        public int $receivablesMinor,
        public int $differenceMinor,
        public int $owedMinor,
        public int $overdueMinor,
        public int $overdueCount,
        public int $creditsMinor,
    ) {}

    /** Whether the aging's total equals the ledger's receivables on the date, customer by customer. */
    public function matchesTheLedger(): bool
    {
        return $this->differenceMinor === 0 && array_filter(array_column($this->customers, 'difference_minor')) === [];
    }

    /** Nothing open and no credit: "Nobody owes you anything". */
    public function isEmpty(): bool
    {
        return $this->customers === [];
    }

    /**
     * Customer, each bucket, Credit and Total, a row per customer, then the
     * totals and the receivables account's balance on the date; a minus is
     * credit.
     */
    public function csv(): string
    {
        $csv = new CsvWriter(['Customer', ...array_column($this->buckets, 'label'), 'Credit', 'Total']);

        foreach ($this->customers as $row) {
            $csv->row([$row['customer'], ...array_map(Money::ofMinor(...), array_values($row['buckets'])), Money::ofMinor($row['credit_minor']), Money::ofMinor($row['total_minor'])]);
        }

        $csv->row(['Totals', ...array_map(Money::ofMinor(...), array_values($this->totals['buckets'])), Money::ofMinor($this->totals['credit_minor']), Money::ofMinor($this->totals['total_minor'])]);
        $account = LedgerAccount::query()->where('role', 'receivables')->first();
        $csv->row([$account === null ? 'Receivables' : "{$account->code} {$account->name} on ".Dates::words($this->date), ...array_fill(0, count($this->buckets) + 1, null), Money::ofMinor($this->receivablesMinor)]);

        return $csv->contents();
    }
}
