<?php

namespace App\Console\Commands;

use App\Banking\BankCheck;
use App\Ledger\LedgerCheck;
use Illuminate\Console\Command;

/**
 * php artisan anvil:ledger:check: checks the ledger as it is stored (see
 * App\Ledger\LedgerCheck) and names every fault. Plain lines, one per fault,
 * then "PASS: ..." or "FAIL: ...". Exit 0 when the ledger is whole, 1 when a
 * fault is found. When bank starts stand, a second PASS line says how many
 * were checked with it. It only reads.
 */
final class LedgerCheckCommand extends Command
{
    protected $signature = 'anvil:ledger:check';

    protected $description = 'Check that every entry balances, the ledger sums to zero, numbers have no gap, the fingerprint chain verifies, nothing was posted into closed books, every reversal mirrors its original and every bank start agrees to the cent';

    public function handle(LedgerCheck $check, BankCheck $bank): int
    {
        $faults = $check->run();
        $counts = $check->counts();

        foreach ($faults as $fault) {
            $this->line("FAULT ({$fault->code}): {$fault->sentence}");
        }

        if ($faults !== []) {
            $this->line(sprintf('FAIL: %d %s in %d entries and %d lines.', count($faults), count($faults) === 1 ? 'fault' : 'faults', $counts['entries'], $counts['lines']));

            return self::FAILURE;
        }

        $this->line(sprintf('PASS: %d entries and %d lines checked; every entry balances, the ledger sums to zero, numbers have no gap, the fingerprint chain verifies, nothing was posted into closed books, and every reversal mirrors its original.', $counts['entries'], $counts['lines']));

        if (($starts = $bank->count()) > 0) {
            $this->line(sprintf('PASS: %d bank %s checked; the books\' balance less what was outstanding is the bank\'s balance to the cent, and no account has two.', $starts, $starts === 1 ? 'start' : 'starts'));
        }

        return self::SUCCESS;
    }
}
