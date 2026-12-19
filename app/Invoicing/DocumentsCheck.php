<?php

namespace App\Invoicing;

use App\Ledger\LedgerFault;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoiceLine;

/**
 * What `php artisan anvil:documents:check` checks (the invoicing plan's
 * sections H and K): every issued invoice and credit note has its PDF in the
 * "documents" store, and the file's bytes still have the SHA-256 the
 * document keeps; and every issued invoice's totals are what its lines give
 * by section E's rules. Carried-in items have no PDF and no lines, and are
 * left out. It only reads: a missing or changed file is named, never made
 * again.
 */
final class DocumentsCheck
{
    /** @var array{invoices: int, credit_notes: int} */
    private array $counts = ['invoices' => 0, 'credit_notes' => 0];

    /** @return list<LedgerFault> every fault found, in document order */
    public function run(): array
    {
        $faults = [];
        $this->counts = ['invoices' => 0, 'credit_notes' => 0];

        foreach (Invoice::query()->where('kind', Invoice::KIND_INVOICE)->orderBy('id')->get() as $invoice) {
            $this->counts['invoices']++;
            array_push($faults, ...$this->file($invoice->pdf_sha256, $invoice->number));
            array_push($faults, ...$this->totals($invoice));
        }

        foreach (CreditNote::query()->where('kind', 'credit_note')->orderBy('id')->get() as $creditNote) {
            $this->counts['credit_notes']++;
            array_push($faults, ...$this->file($creditNote->pdf_sha256, $creditNote->number));
        }

        return $faults;
    }

    /** @return array{invoices: int, credit_notes: int} how many documents the last run checked */
    public function counts(): array
    {
        return $this->counts;
    }

    /** @return list<LedgerFault> */
    private function file(?string $hash, string $number): array
    {
        return match (StoredDocuments::fault($hash)) {
            null => [],
            StoredDocumentFault::MISSING => [new LedgerFault(StoredDocumentFault::MISSING, "{$number}: its stored PDF is missing from the documents store.")],
            default => [new LedgerFault(StoredDocumentFault::CHANGED, "{$number}: its stored PDF no longer matches the SHA-256 the document keeps.")],
        };
    }

    /** @return list<LedgerFault> */
    private function totals(Invoice $invoice): array
    {
        $lines = InvoiceLine::query()->where('invoice_id', $invoice->id)->orderBy('line_no')->get();
        $figures = InvoiceArithmetic::figures(
            $lines->map(static fn (InvoiceLine $line): array => [
                'quantity' => $line->quantity,
                'unit_price_minor' => $line->unit_price_minor,
                'taxable' => (bool) $line->taxable,
                'account_id' => $line->account_id,
            ])->all(),
            (bool) $invoice->tax_exempt,
            $invoice->tax_rate_millionths,
        );

        $kept = [$invoice->subtotal_minor, $invoice->taxable_minor, $invoice->exempt_minor, $invoice->tax_minor, $invoice->total_minor];
        $worked = [$figures->subtotalMinor, $figures->taxableMinor, $figures->exemptMinor, $figures->taxMinor, $figures->totalMinor];
        $faults = [];

        foreach ($lines as $index => $line) {
            if ($figures->lineAmounts[$index] !== $line->amount_minor) {
                $faults[] = new LedgerFault('line_amount_differs', "{$invoice->number}: line {$line->line_no}'s amount is not its quantity times its unit price.");
            }
        }

        if ($kept !== $worked) {
            $faults[] = new LedgerFault('totals_differ', "{$invoice->number}: its totals are not what its lines add up to.");
        }

        return $faults;
    }
}
