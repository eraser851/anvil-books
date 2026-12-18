<?php

namespace App\Csv;

use App\Ledger\Refusal;

/**
 * One row of an imported file in its preview: its number as a spreadsheet
 * shows it, the cells as read, what the row became (the importer's own
 * values: an account's fields, a matched account and amount), and either
 * READY, UNCHANGED (already there: the import adds nothing for it) or
 * REFUSED with every reason.
 */
final readonly class ImportRow
{
    public const READY = 'ready';

    public const UNCHANGED = 'unchanged';

    public const REFUSED = 'refused';

    /**
     * @param  array<string, string>  $cells
     * @param  array<string, mixed>  $values
     * @param  list<Refusal>  $refusals
     */
    public function __construct(
        public int $row,
        public array $cells,
        public array $values,
        public array $refusals,
        public bool $unchanged = false,
    ) {}

    public function status(): string
    {
        return $this->refusals !== [] ? self::REFUSED : ($this->unchanged ? self::UNCHANGED : self::READY);
    }

    public function isRefused(): bool
    {
        return $this->refusals !== [];
    }
}
