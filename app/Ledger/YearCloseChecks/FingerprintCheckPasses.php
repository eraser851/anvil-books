<?php

namespace App\Ledger\YearCloseChecks;

use App\Ledger\LedgerCheck;
use App\Ledger\YearCloseCheck;
use App\Ledger\YearCloseResult;

/**
 * The ledger check passes: the fingerprint chain verifies, and so does every
 * other check of `anvil:ledger:check` (the whole check runs, not the chain
 * alone).
 */
final class FingerprintCheckPasses implements YearCloseCheck
{
    public function __construct(private readonly LedgerCheck $check) {}

    public function key(): string
    {
        return 'fingerprint_check_passes';
    }

    public function run(int $fiscalYear, string $start, string $end): YearCloseResult
    {
        $faults = $this->check->run();

        return new YearCloseResult($faults === [], $faults === [], $faults === [] ? null : sprintf(
            'The ledger check found %d %s; run php artisan anvil:ledger:check.',
            count($faults),
            count($faults) === 1 ? 'fault' : 'faults',
        ));
    }
}
