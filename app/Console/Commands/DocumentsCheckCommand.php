<?php

namespace App\Console\Commands;

use App\Checks\CheckedPart;
use App\Checks\StoredCheck;
use App\Ledger\LedgerFault;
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
 * is safe to run at any time, for example after a restore. The parts and their
 * order are App\Checks\StoredCheck's, which Settings › About runs too and keeps
 * the result of; this keeps nothing.
 */
final class DocumentsCheckCommand extends Command
{
    protected $signature = 'anvil:documents:check';

    protected $description = 'Check that every issued invoice\'s and credit note\'s stored PDF and every receipt\'s stored file is there and unchanged, that every invoice\'s and credit note\'s totals match its lines, that vendor bills agree with their lines, their payments and payables, that the answers to schedules\' dates name documents that are there, and that estimates have their figures, their numbers, their stored PDFs, answers that fit them and no line invoiced twice unless it was taken again';

    public function handle(StoredCheck $check): int
    {
        $whole = true;

        foreach (StoredCheck::PARTS as $name) {
            $part = $check->part($name);

            if ($part->covers) {
                [$checked, $pass] = $this->words($part, $check);
                $whole = $this->result($part->faults, $checked, "{$checked} checked; {$pass}") && $whole;
            }
        }

        foreach (['documents' => [$check->documents->unused(), 'invoice, credit note or estimate'], 'receipts' => [$check->receipts->unused(), 'receipt']] as $store => [$hashes, $what]) {
            foreach ($hashes as $hash) {
                $this->line("NOTE (unused_file): {$store}/{$hash}: no {$what} uses this file. It is not a fault, and it is left where it is.");
            }
        }

        foreach ($check->bills->notes() as $note) {
            $this->line("NOTE (carried_in_differs): {$note} It is not a fault.");
        }

        return $whole ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{string, string} what a part checked, and what is so when it finds no fault */
    private function words(CheckedPart $part, StoredCheck $check): array
    {
        $counted = static fn (string $of, string $one, string $many): string => $part->counts[$of].' '.($part->counts[$of] === 1 ? $one : $many);

        return match ($part->name) {
            StoredCheck::DOCUMENTS => [
                $counted('invoices', 'invoice', 'invoices').' and '.$counted('credit_notes', 'credit note', 'credit notes'),
                "every stored PDF is there and matches its SHA-256, and every invoice's and credit note's totals match its lines.",
            ],
            StoredCheck::RECEIPTS => [
                $counted('receipts', 'receipt', 'receipts'),
                'every stored file is there and matches its SHA-256.',
            ],
            StoredCheck::BILLS => [
                $counted('bills', 'bill, bill payment, vendor credit or refund', 'bills, bill payments, vendor credits and refunds'),
                'every total matches its lines, nothing is applied twice over, and payables by vendor match them.',
            ],
            StoredCheck::SCHEDULES => [
                $counted('schedules', 'schedule', 'schedules').' and '.$counted('answers', 'answered date', 'answered dates'),
                'every answer names a document that is there, or a draft that was discarded, and no date and no document is answered twice over.',
            ],
            StoredCheck::ESTIMATES => [
                $counted('estimates', 'estimate', 'estimates'),
                'every total matches its lines, every number follows the one before, every stored PDF is there and matches its SHA-256, and every estimate has the draft it was issued from.'
                    .($check->estimates->followed() ? ' Every answer and every replacement fits its estimate.' : '')
                    .($check->estimates->invoiced() ? ' Every line copied to an invoice is an estimate\'s, and is on no more invoices than it was copied times.' : ''),
            ],
        };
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
