<?php

namespace App\Console\Commands;

use App\Bills\BillsCheck;
use App\Estimates\EstimatesCheck;
use App\Expenses\ReceiptsCheck;
use App\Invoicing\DocumentsCheck;
use App\Ledger\LedgerFault;
use App\Recurring\SchedulesCheck;
use Illuminate\Console\Command;

/**
 * php artisan anvil:documents:check: checks every stored file a document
 * keeps against its SHA-256. First every issued document's stored PDF, and
 * every issued invoice's and credit note's totals against their lines (see
 * App\Invoicing\DocumentsCheck); then, when there are any, every receipt's
 * file (App\Expenses\ReceiptsCheck); then, once there is a payables start date
 * or a bill, vendor bills against their lines, what settled them and the
 * payables account (App\Bills\BillsCheck); then, once there is a schedule, the
 * answers to schedules' dates against the documents they name
 * (App\Recurring\SchedulesCheck); then, once there is an estimate, estimates'
 * figures, numbers, drafts, stored PDFs, answers, replacements and lines copied
 * to invoices (App\Estimates\EstimatesCheck). For each, plain lines, one per
 * fault, then "PASS: ..." or "FAIL: ...". Last, a "NOTE" line for what is not a
 * fault: a stored file that nothing uses, and a vendor whose carried-in items
 * are not what payables held. Exit 0 when everything is whole, 1 when a fault
 * is found. It only reads and never makes, replaces or deletes a file, so it
 * is safe to run at any time, for example after a restore.
 */
final class DocumentsCheckCommand extends Command
{
    protected $signature = 'anvil:documents:check';

    protected $description = 'Check that every issued invoice\'s and credit note\'s stored PDF and every receipt\'s stored file is there and unchanged, that every invoice\'s and credit note\'s totals match its lines, that vendor bills agree with their lines, their payments and payables, that the answers to schedules\' dates name documents that are there, and that estimates have their figures, their numbers, their stored PDFs, answers that fit them and no line invoiced twice unless it was taken again';

    public function handle(DocumentsCheck $documents, ReceiptsCheck $receipts, BillsCheck $bills, SchedulesCheck $schedules, EstimatesCheck $estimates): int
    {
        $faults = $documents->run();
        $counts = $documents->counts();
        $checked = sprintf('%d %s and %d credit %s', $counts['invoices'], $counts['invoices'] === 1 ? 'invoice' : 'invoices', $counts['credit_notes'], $counts['credit_notes'] === 1 ? 'note' : 'notes');
        $whole = $this->result($faults, $checked, "{$checked} checked; every stored PDF is there and matches its SHA-256, and every invoice's and credit note's totals match its lines.");

        $faults = $receipts->run();

        if ($receipts->count() > 0) {
            $checked = $receipts->count().($receipts->count() === 1 ? ' receipt' : ' receipts');
            $whole = $this->result($faults, $checked, "{$checked} checked; every stored file is there and matches its SHA-256.") && $whole;
        }

        $faults = $bills->run();

        if ($bills->covers()) {
            $checked = $bills->count().($bills->count() === 1 ? ' bill, bill payment, vendor credit or refund' : ' bills, bill payments, vendor credits and refunds');
            $whole = $this->result($faults, $checked, "{$checked} checked; every total matches its lines, nothing is applied twice over, and payables by vendor match them.") && $whole;
        }

        $faults = $schedules->run();

        if ($schedules->covers()) {
            $checked = sprintf('%d %s and %d answered %s', $schedules->schedules(), $schedules->schedules() === 1 ? 'schedule' : 'schedules', $schedules->count(), $schedules->count() === 1 ? 'date' : 'dates');
            $whole = $this->result($faults, $checked, "{$checked} checked; every answer names a document that is there, or a draft that was discarded, and no date and no document is answered twice over.") && $whole;
        }

        $faults = $estimates->run();

        if ($estimates->covers()) {
            $checked = $estimates->count().($estimates->count() === 1 ? ' estimate' : ' estimates');
            $whole = $this->result($faults, $checked, "{$checked} checked; every total matches its lines, every number follows the one before, every stored PDF is there and matches its SHA-256, and every estimate has the draft it was issued from.".($estimates->followed() ? ' Every answer and every replacement fits its estimate.' : '').($estimates->invoiced() ? ' Every line copied to an invoice is an estimate\'s, and is on no more invoices than it was copied times.' : '')) && $whole;
        }

        foreach (['documents' => [$documents->unused(), 'invoice, credit note or estimate'], 'receipts' => [$receipts->unused(), 'receipt']] as $store => [$hashes, $what]) {
            foreach ($hashes as $hash) {
                $this->line("NOTE (unused_file): {$store}/{$hash}: no {$what} uses this file. It is not a fault, and it is left where it is.");
            }
        }

        foreach ($bills->notes() as $note) {
            $this->line("NOTE (carried_in_differs): {$note} It is not a fault.");
        }

        return $whole ? self::SUCCESS : self::FAILURE;
    }

    /**
     * One part's lines, and whether it is whole.
     *
     * @param  list<LedgerFault>  $faults
     */
    private function result(array $faults, string $checked, string $pass): bool
    {
        foreach ($faults as $fault) {
            $this->line("FAULT ({$fault->code}): {$fault->sentence}");
        }

        $this->line($faults === [] ? "PASS: {$pass}" : sprintf('FAIL: %d %s in %s.', count($faults), count($faults) === 1 ? 'fault' : 'faults', $checked));

        return $faults === [];
    }
}
