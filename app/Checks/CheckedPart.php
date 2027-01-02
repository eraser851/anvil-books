<?php

namespace App\Checks;

use App\Ledger\LedgerFault;

/** What one part of the check of stored documents and files found (StoredCheck). */
final readonly class CheckedPart
{
    /**
     * @param  bool  $covers  whether there was anything of its kind to check
     * @param  array<string, int>  $counts  how many of what it read
     * @param  list<LedgerFault>  $faults
     */
    public function __construct(public string $name, public bool $covers, public array $counts, public array $faults) {}
}
