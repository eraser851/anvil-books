<?php

namespace App\Banking;

use App\Models\BankImport;

/** What an import did: the row it wrote, or none when it brought in no line (R5). */
final readonly class ImportResult
{
    public function __construct(
        public ?BankImport $import,
        public ImportCounts $counts,
    ) {}

    /** The result of a form that was sent before. */
    public static function of(BankImport $import): self
    {
        return new self($import, new ImportCounts(
            $import->new_count, $import->already_here_count, $import->looks_alike_count,
            $import->before_start_count, $import->reconciled_count, $import->left_out_count,
        ));
    }
}
