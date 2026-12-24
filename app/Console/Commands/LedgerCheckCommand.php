<?php

namespace App\Console\Commands;

use App\Banking\BankCheck;
use App\Ledger\LedgerCheck;
use Illuminate\Console\Command;

/**
 * php artisan anvil:ledger:check: checks the ledger as it is stored (see
 * App\Ledger\LedgerCheck) and names every fault. Plain lines, one per fault,
 * then "PASS: ..." or "FAIL: ...". Exit 0 when the ledger is whole, 1 when a
 * fault is found. A PASS line more says how many bank starts, imports,
 * matches, deposits, rules and finished statements were checked with it, for
 * each of these there is. It only reads.
 */
final class LedgerCheckCommand extends Command
{
    protected $signature = 'anvil:ledger:check';

    protected $description = 'Check that every entry balances, the ledger sums to zero, numbers have no gap, the fingerprint chain verifies, nothing was posted into closed books, every reversal mirrors its original, every bank start agrees to the cent, every bank import agrees with its lines, every bank match agrees to the cent, every deposit agrees with its entry, every bank rule can be followed and every finished statement still adds up';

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

        if (($imports = $bank->importCounts())['imports'] > 0) {
            $this->line(sprintf('PASS: %d bank %s checked, with %s bank %s; the counts add up to each file\'s lines, and no line is here twice.', $imports['imports'], $imports['imports'] === 1 ? 'import' : 'imports', number_format($imports['lines']), $imports['lines'] === 1 ? 'line' : 'lines'));
        }

        if (($matches = $bank->matchCount()) > 0) {
            $this->line(sprintf('PASS: %s bank %s checked; the two sides of each are equal to the cent, on one account, and no line is in two.', number_format($matches), $matches === 1 ? 'match' : 'matches'));
        }

        if (array_sum($deposits = $bank->depositCounts()) > 0) {
            $this->line(sprintf(
                'PASS: %s %s and %s returned %s checked; each agrees with its entry line for line, and no payment is in two deposits.',
                number_format($deposits['deposits']),
                $deposits['deposits'] === 1 ? 'deposit' : 'deposits',
                number_format($deposits['returns']),
                $deposits['returns'] === 1 ? 'payment' : 'payments',
            ));
        }

        if (($rules = $bank->ruleCount()) > 0) {
            $this->line(sprintf('PASS: %s bank %s checked; each says something that can be suggested, and no two have the same place.', number_format($rules), $rules === 1 ? 'rule' : 'rules'));
        }

        if (($statements = $bank->statementCount()) > 0) {
            $this->line(sprintf('PASS: %s finished %s checked; the bank\'s lines come to each closing balance, all are matched, and the books say the same as when it was finished.', number_format($statements), $statements === 1 ? 'statement' : 'statements'));
        }

        return self::SUCCESS;
    }
}
