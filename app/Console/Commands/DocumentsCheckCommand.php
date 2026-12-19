<?php

namespace App\Console\Commands;

use App\Invoicing\DocumentsCheck;
use Illuminate\Console\Command;

/**
 * php artisan anvil:documents:check: checks every issued document's stored
 * PDF against the SHA-256 it keeps, and every issued invoice's and credit note's totals against
 * their lines (see App\Invoicing\DocumentsCheck). Plain lines, one per fault,
 * then "PASS: ..." or "FAIL: ...". Exit 0 when every document is whole, 1
 * when a fault is found. It only reads and never makes a PDF again, so it is
 * safe to run at any time, for example after a restore.
 */
final class DocumentsCheckCommand extends Command
{
    protected $signature = 'anvil:documents:check';

    protected $description = 'Check that every issued invoice\'s and credit note\'s stored PDF is there and unchanged, and that every invoice\'s and credit note\'s totals match its lines';

    public function handle(DocumentsCheck $check): int
    {
        $faults = $check->run();
        $counts = $check->counts();
        $checked = sprintf('%d %s and %d credit %s', $counts['invoices'], $counts['invoices'] === 1 ? 'invoice' : 'invoices', $counts['credit_notes'], $counts['credit_notes'] === 1 ? 'note' : 'notes');

        foreach ($faults as $fault) {
            $this->line("FAULT ({$fault->code}): {$fault->sentence}");
        }

        if ($faults !== []) {
            $this->line(sprintf('FAIL: %d %s in %s.', count($faults), count($faults) === 1 ? 'fault' : 'faults', $checked));

            return self::FAILURE;
        }

        $this->line("PASS: {$checked} checked; every stored PDF is there and matches its SHA-256, and every invoice's and credit note's totals match its lines.");

        return self::SUCCESS;
    }
}
