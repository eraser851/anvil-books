<?php

namespace App\Estimates;

use App\History\Action;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\InvoiceArithmetic;
use App\Invoicing\StoredDocumentFault;
use App\Invoicing\StoredDocuments;
use App\Ledger\LedgerFault;
use App\Models\Estimate;
use App\Models\EstimateDraft;
use App\Models\EstimateLine;
use App\Models\HistoryEntry;
use App\Models\Sequence;

/**
 * Estimates' part of `php artisan anvil:documents:check`: every issued
 * estimate's figures are what its lines and its rate give; its stored PDF is
 * there and has the SHA-256 it keeps; the draft it was issued from names it;
 * and the numbers run one after another with none left out and none given
 * twice, but where the next number was set forward (which the history holds).
 * It says nothing while there is no estimate. It only reads: nothing is made
 * again and nothing is put right.
 */
final class EstimatesCheck
{
    private int $count = 0;

    /** Whether there is anything to check. */
    public function covers(): bool
    {
        return $this->count > 0;
    }

    /** How many estimates the last run checked. */
    public function count(): int
    {
        return $this->count;
    }

    /** @return list<LedgerFault> every fault found, in the order the estimates were issued */
    public function run(): array
    {
        $faults = [];
        $estimates = Estimate::query()->orderBy('id')->get();
        $this->count = $estimates->count();
        $named = EstimateDraft::query()->whereNotNull('issued_estimate_id')->pluck('issued_estimate_id')->map(static fn (mixed $id): int => (int) $id)->flip()->all();

        foreach ($estimates as $estimate) {
            array_push($faults, ...self::figures($estimate), ...self::file($estimate));

            if (! isset($named[$estimate->id])) {
                $faults[] = new LedgerFault('no_draft', "{$estimate->number}: no draft names it as the estimate it became.");
            }
        }

        return [...$faults, ...self::numbers($estimates->pluck('number')->all())];
    }

    /** @return list<LedgerFault> */
    private static function figures(Estimate $estimate): array
    {
        $lines = EstimateLine::query()->where('estimate_id', $estimate->id)->orderBy('line_no')->get()->all();
        $figures = InvoiceArithmetic::figures(array_map(static fn (EstimateLine $line): array => [
            'quantity' => $line->quantity,
            'unit_price_minor' => $line->unit_price_minor,
            'taxable' => (bool) $line->taxable,
            'account_id' => $line->account_id,
        ], $lines), (bool) $estimate->tax_exempt, $estimate->tax_rate_millionths);
        $faults = [];

        foreach ($lines as $index => $line) {
            if ($figures->lineAmounts[$index] !== $line->amount_minor) {
                $faults[] = new LedgerFault('line_amount_differs', "{$estimate->number}: line {$line->line_no}'s amount is not its quantity times its unit price.");
            }
        }

        $kept = [$estimate->subtotal_minor, $estimate->taxable_minor, $estimate->exempt_minor, $estimate->tax_minor, $estimate->total_minor];

        if ($kept !== [$figures->subtotalMinor, $figures->taxableMinor, $figures->exemptMinor, $figures->taxMinor, $figures->totalMinor]) {
            $faults[] = new LedgerFault('totals_differ', "{$estimate->number}: its totals are not what its lines add up to.");
        }

        return $faults;
    }

    /** @return list<LedgerFault> */
    private static function file(Estimate $estimate): array
    {
        return match (StoredDocuments::fault($estimate->pdf_sha256)) {
            null => [],
            StoredDocumentFault::MISSING => [new LedgerFault(StoredDocumentFault::MISSING, "{$estimate->number}: its stored PDF is missing from the documents store.")],
            default => [new LedgerFault(StoredDocumentFault::CHANGED, "{$estimate->number}: its stored PDF no longer matches the SHA-256 the estimate keeps.")],
        };
    }

    /**
     * @param  list<string>  $numbers  in the order they were given
     * @return list<LedgerFault>
     */
    private static function numbers(array $numbers): array
    {
        if ($numbers === []) {
            return [];
        }

        [$prefix, $padding] = DocumentNumbers::SEQUENCES[DocumentNumbers::ESTIMATE];
        $digits = static fn (string $number): int => (int) substr($number, strlen($prefix));
        $words = static fn (int $number): string => $prefix.str_pad((string) $number, $padding, '0', STR_PAD_LEFT);
        $setTo = [];

        foreach (HistoryEntry::query()->where('action', Action::SEQUENCE_NEXT_SET)->get() as $set) {
            if (($set->new_values['key'] ?? null) === DocumentNumbers::ESTIMATE) {
                $setTo[$digits((string) $set->new_values['next'])] = true;
            }
        }

        $faults = [];
        $next = 1;

        foreach ($numbers as $number) {
            $given = $digits($number);

            if ($given < $next) {
                $faults[] = new LedgerFault('number_repeated', "{$number}: it was given after ".$words($next - 1).', so its number was used before or is out of order.');

                continue;
            }

            if ($given > $next && ! isset($setTo[$given])) {
                $faults[] = new LedgerFault('number_left_out', "{$number}: the number before it is not there. ".$words($next).' was the next one.');
            }

            $next = $given + 1;
        }

        $sequence = Sequence::query()->where('key', DocumentNumbers::ESTIMATE)->value('next_number');

        if ((int) $sequence < $next) {
            $faults[] = new LedgerFault('next_number_used', 'The next estimate would be '.$words((int) $sequence).', which is given already.');
        }

        return $faults;
    }
}
