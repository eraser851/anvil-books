<?php

namespace App\Invoicing;

use App\Ledger\FaultPlace;
use App\Ledger\LedgerFault;
use App\Models\CreditNote;
use App\Models\CreditNoteLine;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\InvoiceLine;

/**
 * What `php artisan anvil:documents:check` checks (the invoicing plan's
 * sections H and K): every issued invoice and credit note has its PDF in the
 * "documents" store, and the file's bytes still have the SHA-256 the
 * document keeps; and every issued invoice's and credit note's totals are
 * what its lines give by section E's rules (a credit note's tax follows
 * section D's cap, so for it the check is that the total is the subtotal and
 * the tax kept, and the tax is not more than its taxable amount at the kept
 * rate gives). Carried-in invoices and carried-in credits have no PDF, no
 * lines and no entry: they are not counted and never a fault. It only reads:
 * a missing or changed file is named, never made again, and a stored file no
 * document names (unused(), estimates counted) is listed, never deleted. The receipts'
 * part of the command is App\Expenses\ReceiptsCheck, and the estimates'
 * App\Estimates\EstimatesCheck.
 */
final class DocumentsCheck
{
    private const INVOICE = 'invoice';

    private const CREDIT_NOTE = 'credit_note';

    /** @var array{invoices: int, credit_notes: int} */
    private array $counts = ['invoices' => 0, 'credit_notes' => 0];

    /** @return list<LedgerFault> every fault found, in document order */
    public function run(): array
    {
        $faults = [];
        $this->counts = ['invoices' => 0, 'credit_notes' => 0];

        foreach (Invoice::query()->where('kind', Invoice::KIND_INVOICE)->orderBy('id')->get() as $invoice) {
            $this->counts['invoices']++;
            array_push($faults, ...self::file($invoice->pdf_sha256, $invoice->number, self::INVOICE, $invoice->id));
            array_push($faults, ...$this->invoiceTotals($invoice));
        }

        foreach (CreditNote::query()->where('kind', CreditNote::KIND_CREDIT_NOTE)->orderBy('id')->get() as $creditNote) {
            $this->counts['credit_notes']++;
            array_push($faults, ...self::file($creditNote->pdf_sha256, $creditNote->number, self::CREDIT_NOTE, $creditNote->id));
            array_push($faults, ...$this->creditNoteTotals($creditNote));
        }

        return $faults;
    }

    /** @return array{invoices: int, credit_notes: int} how many documents the last run checked */
    public function counts(): array
    {
        return $this->counts;
    }

    /** @return list<string> the SHA-256 of each file in the store that no invoice, credit note or estimate names */
    public function unused(): array
    {
        // The files first: one being issued now has its row soon after its file.
        $stored = DocumentStore::store()->hashes();

        return array_values(array_diff($stored, Invoice::query()->whereNotNull('pdf_sha256')->pluck('pdf_sha256')->all(), CreditNote::query()->whereNotNull('pdf_sha256')->pluck('pdf_sha256')->all(), Estimate::query()->pluck('pdf_sha256')->all()));
    }

    /**
     * What is wrong with the stored PDF of an issued document, if anything.
     *
     * @return list<LedgerFault>
     */
    public static function file(?string $hash, string $number, string $type, int $id, string $keeps = 'document'): array
    {
        return match (StoredDocuments::fault($hash)) {
            null => [],
            StoredDocumentFault::MISSING => [new LedgerFault(StoredDocumentFault::MISSING, "{$number}: its stored PDF is missing from the documents store.", new FaultPlace($type, $id, $number))],
            default => [new LedgerFault(StoredDocumentFault::CHANGED, "{$number}: its stored PDF no longer matches the SHA-256 the {$keeps} keeps.", new FaultPlace($type, $id, $number, unreadable: ! StoredDocuments::readable(DocumentStore::store(), (string) $hash)))],
        };
    }

    /** @return list<LedgerFault> */
    private function invoiceTotals(Invoice $invoice): array
    {
        $lines = InvoiceLine::query()->where('invoice_id', $invoice->id)->orderBy('line_no')->get()->all();
        [$faults, $figures] = $this->lineFaults(self::INVOICE, $invoice->id, $invoice->number, $lines, (bool) $invoice->tax_exempt, $invoice->tax_rate_millionths);

        $kept = [$invoice->subtotal_minor, $invoice->taxable_minor, $invoice->exempt_minor, $invoice->tax_minor, $invoice->total_minor];
        $worked = [$figures->subtotalMinor, $figures->taxableMinor, $figures->exemptMinor, $figures->taxMinor, $figures->totalMinor];

        if ($kept !== $worked) {
            $faults[] = new LedgerFault('totals_differ', "{$invoice->number}: its totals are not what its lines add up to.", new FaultPlace(self::INVOICE, $invoice->id, $invoice->number));
        }

        return $faults;
    }

    /** @return list<LedgerFault> */
    private function creditNoteTotals(CreditNote $creditNote): array
    {
        $lines = CreditNoteLine::query()->where('credit_note_id', $creditNote->id)->orderBy('line_no')->get()->all();
        [$faults, $figures] = $this->lineFaults(self::CREDIT_NOTE, $creditNote->id, $creditNote->number, $lines, (bool) $creditNote->tax_exempt, $creditNote->tax_rate_millionths);

        $kept = [$creditNote->subtotal_minor, $creditNote->taxable_minor, $creditNote->exempt_minor, $creditNote->total_minor];
        $worked = [$figures->subtotalMinor, $figures->taxableMinor, $figures->exemptMinor, $creditNote->subtotal_minor + $creditNote->tax_minor];

        if ($kept !== $worked || $creditNote->tax_minor < 0 || $creditNote->tax_minor > $figures->taxMinor) {
            $faults[] = new LedgerFault('totals_differ', "{$creditNote->number}: its totals are not what its lines add up to.", new FaultPlace(self::CREDIT_NOTE, $creditNote->id, $creditNote->number));
        }

        return $faults;
    }

    /**
     * Each line's amount checked, and the figures its lines give.
     *
     * @param  list<InvoiceLine|CreditNoteLine>  $lines
     * @return array{0: list<LedgerFault>, 1: InvoiceFigures}
     */
    private function lineFaults(string $type, int $id, string $number, array $lines, bool $exempt, ?int $rateMillionths): array
    {
        $figures = InvoiceArithmetic::figures(array_map(static fn (InvoiceLine|CreditNoteLine $line): array => [
            'quantity' => $line->quantity,
            'unit_price_minor' => $line->unit_price_minor,
            'taxable' => (bool) $line->taxable,
            'account_id' => $line->account_id,
        ], $lines), $exempt, $rateMillionths);

        $faults = [];

        foreach ($lines as $index => $line) {
            if ($figures->lineAmounts[$index] !== $line->amount_minor) {
                $faults[] = new LedgerFault('line_amount_differs', "{$number}: line {$line->line_no}'s amount is not its quantity times its unit price.", new FaultPlace($type, $id, $number, line: $line->line_no));
            }
        }

        return [$faults, $figures];
    }
}
