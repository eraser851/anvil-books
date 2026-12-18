<?php

namespace App\Csv;

use App\Ledger\Refusal;
use App\Ledger\Refused;

/**
 * What an import would do, row by row, with nothing written. An import is
 * all or nothing (the mockups: "Nothing is added until every row is ready"):
 * it goes ahead only when no row is refused.
 */
final readonly class ImportPreview
{
    /**
     * @param  list<ImportRow>  $rows
     */
    public function __construct(public array $rows) {}

    /** Every row ready or already there. */
    public function isReady(): bool
    {
        return $this->refused() === [];
    }

    /** @return list<ImportRow> */
    public function refused(): array
    {
        return array_values(array_filter($this->rows, static fn (ImportRow $row): bool => $row->isRefused()));
    }

    /** @return list<ImportRow> the rows the import would add */
    public function ready(): array
    {
        return array_values(array_filter($this->rows, static fn (ImportRow $row): bool => $row->status() === ImportRow::READY));
    }

    /** @return list<ImportRow> */
    public function unchanged(): array
    {
        return array_values(array_filter($this->rows, static fn (ImportRow $row): bool => $row->status() === ImportRow::UNCHANGED));
    }

    /**
     * The refusal of the import as a whole: every refused row's reasons, each
     * sentence starting with its row number.
     *
     * @throws Refused when a row is refused
     */
    public function requireReady(): void
    {
        $refusals = [];

        foreach ($this->refused() as $row) {
            foreach ($row->refusals as $refusal) {
                $refusals[] = str_starts_with($refusal->sentence, "Row {$row->row} ") ? $refusal : new Refusal($refusal->reason, "Row {$row->row}: {$refusal->sentence}");
            }
        }

        if ($refusals !== []) {
            throw new Refused($refusals);
        }
    }
}
