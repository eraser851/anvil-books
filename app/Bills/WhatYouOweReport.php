<?php

namespace App\Bills;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Ledger\Dates;
use App\Models\LedgerAccount;

/**
 * What you owe on a date, as Payables worked it out, the twin of
 * App\Invoicing\AgingReport: plain figures a page prints without arithmetic.
 * Money in whole cents; the credit a vendor holds is a minus in its own column
 * (a page writes it in brackets).
 *
 *  - vendors: per vendor, its ages, its credit, its total, what payables hold
 *    for it and the difference (zero when they agree);
 *  - bills: each bill still owed something, the earliest due first;
 *  - totals, and beside them payables in the ledger on the date and the
 *    difference, the total less payables;
 *  - overdue: what is owed on bills past their due date, and how many;
 *  - from: what the difference comes from, or null when there is none.
 *
 * What a difference comes from:
 *  - NOT_STARTED: no payables start date is set, so there are no bills yet;
 *  - BEFORE_THE_START: the date is before the payables start date, when the
 *    ledger alone is the record: of that time only what was still owed at the
 *    start was carried in;
 *  - CARRIED_IN: what was carried in is not what payables held from before the
 *    start date, vendor by vendor (App\Bills\CarriedInCheck says for whom),
 *    or an old entry was reversed since;
 *  - IN_THE_DOCUMENTS: none of these, so the documents and the ledger have
 *    come apart: `php artisan anvil:documents:check` names where.
 */
final readonly class WhatYouOweReport
{
    public const NOT_STARTED = 'not_started';

    public const BEFORE_THE_START = 'before_the_start';

    public const CARRIED_IN = 'carried_in';

    public const IN_THE_DOCUMENTS = 'in_the_documents';

    /**
     * @param  list<array{key: string, label: string}>  $buckets
     * @param  list<array{contact_id: int|null, vendor: string, buckets: array<string, int>, credit_minor: int, total_minor: int, payables_minor: int, difference_minor: int}>  $vendors
     * @param  list<array<string, mixed>>  $bills  as Payables::billsOn() gives them, those owed something only
     * @param  array{buckets: array<string, int>, credit_minor: int, total_minor: int}  $totals
     */
    public function __construct(
        public string $date,
        public ?string $startDate,
        public ?LedgerAccount $account,
        public array $buckets,
        public array $vendors,
        public array $bills,
        public array $totals,
        public int $payablesMinor,
        public int $differenceMinor,
        public int $overdueMinor,
        public int $overdueCount,
        public ?string $from,
    ) {}

    /** What you owe: the open bills less the credits held. */
    public function owedMinor(): int
    {
        return $this->totals['total_minor'];
    }

    /** What the vendors hold of yours, as a plain amount. */
    public function creditsMinor(): int
    {
        return -$this->totals['credit_minor'];
    }

    /** Whether every vendor's total is what payables hold for it on the date. */
    public function matchesTheLedger(): bool
    {
        return $this->from === null;
    }

    /** Nothing owed and no credit held. */
    public function isEmpty(): bool
    {
        return $this->vendors === [];
    }

    /** The vendors whose total is not what payables hold for them. @return list<array{contact_id: int|null, vendor: string, buckets: array<string, int>, credit_minor: int, total_minor: int, payables_minor: int, difference_minor: int}> */
    public function apart(): array
    {
        return array_values(array_filter($this->vendors, static fn (array $row): bool => $row['difference_minor'] !== 0));
    }

    /**
     * Vendor, each age, Credit and Total, a row per vendor, then the totals
     * and the payables account's balance on the date; a minus is credit.
     */
    public function csv(): string
    {
        $csv = new CsvWriter(['Vendor', ...array_column($this->buckets, 'label'), 'Credit', 'Total']);

        foreach ([...$this->vendors, ['vendor' => 'Totals'] + $this->totals] as $row) {
            $csv->row([$row['vendor'], ...array_map(Money::ofMinor(...), array_values($row['buckets'])), Money::ofMinor($row['credit_minor']), Money::ofMinor($row['total_minor'])]);
        }

        $csv->row([$this->account === null ? 'Payables' : "{$this->account->code} {$this->account->name} on ".Dates::words($this->date), ...array_fill(0, count($this->buckets) + 1, null), Money::ofMinor($this->payablesMinor)]);

        return $csv->contents();
    }
}
