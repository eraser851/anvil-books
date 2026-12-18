<?php

namespace App\Ledger\Reports;

use Anvil\Core\Money;
use App\Csv\CsvWriter;
use App\Models\LedgerEntry;

/**
 * A journal, as Journal worked it out: the entries in the range (only those
 * with a line on $accountId when one is given), each with its lines.
 */
final readonly class JournalReport
{
    /**
     * @param  list<array{entry: LedgerEntry, id: int, number: string, date: string, kind: string, memo: string, source: array{type: string, id: int, event: string}, reverses: string|null, reversed_by: string|null, total: Money, lines: list<array{line_no: int, account_id: int, code: string, account: string, contact_id: int|null, contact: string|null, debit: Money, credit: Money, memo: string|null}>}>  $entries
     */
    public function __construct(
        public string $from,
        public string $to,
        public ?int $accountId,
        public array $entries,
    ) {}

    /** One row per line, with its entry's date, number, kind, memo, source and reversal on each. */
    public function csv(): string
    {
        $csv = new CsvWriter(['Date', 'Number', 'Kind', 'Memo', 'Source', 'Reverses', 'Reversed by', 'Line', 'Code', 'Account', 'Contact', 'Debit', 'Credit', 'Line memo']);

        foreach ($this->entries as $entry) {
            foreach ($entry['lines'] as $line) {
                $csv->row([
                    $entry['date'],
                    $entry['number'],
                    $entry['kind'],
                    $entry['memo'],
                    "{$entry['source']['type']} {$entry['source']['id']} {$entry['source']['event']}",
                    $entry['reverses'],
                    $entry['reversed_by'],
                    $line['line_no'],
                    $line['code'],
                    $line['account'],
                    $line['contact'],
                    $line['debit']->isZero() ? null : $line['debit'],
                    $line['credit']->isZero() ? null : $line['credit'],
                    $line['memo'],
                ]);
            }
        }

        return $csv->contents();
    }
}
