<?php

namespace App\Estimates;

use App\History\Action;
use App\Invoicing\DocumentNumbers;
use App\Invoicing\DocumentsCheck;
use App\Invoicing\InvoiceArithmetic;
use App\Ledger\Dates;
use App\Ledger\FaultPlace;
use App\Ledger\LedgerFault;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\EstimateAnswer;
use App\Models\EstimateDraft;
use App\Models\EstimateInvoicing;
use App\Models\EstimateLine;
use App\Models\HistoryEntry;
use App\Models\Invoice;
use App\Models\Sequence;
use Illuminate\Support\Collection;

/**
 * Estimates' part of `php artisan anvil:documents:check`: every issued
 * estimate's figures are what its lines and its rate give; its stored PDF is
 * there and has the SHA-256 it keeps; the draft it was issued from names it;
 * and the numbers run one after another with none left out and none given
 * twice, but where the next number was set forward (which the history holds).
 *
 * Of what became of them: every answer names an estimate that is there, is not
 * dated before it, and was not recorded after the estimate was replaced; and an
 * estimate is replaced once at most, by one for the same contact.
 *
 * Of what was invoiced: every row that says a line was copied to an invoice
 * draft names a line that is there; a line is on no more drafts and invoices
 * that stand than it was copied times (taken again with the tick, it has a row
 * for each, which is all that is kept of the tick); a line of a replaced estimate
 * stands on none; and a contact that an invoice made a customer has that invoice.
 *
 * It says nothing while there is no estimate. It only reads: nothing is made
 * again and nothing is put right.
 */
final class EstimatesCheck
{
    private int $count = 0;

    private int $answers = 0;

    private int $replaced = 0;

    private int $copied = 0;

    public function __construct(private readonly LinePlaces $places) {}

    /** Whether there is anything to check. */
    public function covers(): bool
    {
        return $this->count > 0 || $this->answers > 0 || $this->copied > 0;
    }

    /** Whether the last run found an answer or an estimate that replaces another. */
    public function followed(): bool
    {
        return $this->answers > 0 || $this->replaced > 0;
    }

    /** Whether the last run found a line copied to an invoice draft. */
    public function invoiced(): bool
    {
        return $this->copied > 0;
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
            array_push($faults, ...self::figures($estimate), ...DocumentsCheck::file($estimate->pdf_sha256, $estimate->number, 'estimate', $estimate->id, 'estimate'));

            if (! isset($named[$estimate->id])) {
                $faults[] = new LedgerFault('no_draft', "{$estimate->number}: no draft names it as the estimate it became.", self::at($estimate));
            }
        }

        $replacing = $estimates->whereNotNull('replaces_estimate_id')->groupBy('replaces_estimate_id');
        $this->replaced = $replacing->count();
        array_push($faults, ...self::replacements($estimates->keyBy('id'), $replacing), ...$this->answers($estimates->keyBy('id'), $replacing), ...$this->invoicings($estimates->keyBy('id'), $replacing), ...self::newCustomers());

        return [...$faults, ...self::numbers($estimates->pluck('number', 'id')->all())];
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
                $faults[] = new LedgerFault('line_amount_differs', "{$estimate->number}: line {$line->line_no}'s amount is not its quantity times its unit price.", self::at($estimate, $line->line_no));
            }
        }

        $kept = [$estimate->subtotal_minor, $estimate->taxable_minor, $estimate->exempt_minor, $estimate->tax_minor, $estimate->total_minor];

        if ($kept !== [$figures->subtotalMinor, $figures->taxableMinor, $figures->exemptMinor, $figures->taxMinor, $figures->totalMinor]) {
            $faults[] = new LedgerFault('totals_differ', "{$estimate->number}: its totals are not what its lines add up to.", self::at($estimate));
        }

        return $faults;
    }

    /**
     * @param  Collection<int, Estimate>  $estimates  by id
     * @param  Collection<int, Collection<int, Estimate>>  $replacing  the estimates that name an earlier one, by its id
     * @return list<LedgerFault>
     */
    private static function replacements(Collection $estimates, Collection $replacing): array
    {
        $faults = [];

        foreach ($replacing as $oldId => $by) {
            $old = $estimates->get($oldId);
            $label = $old->number ?? "estimate {$oldId}, which is not there";

            if ($by->count() > 1) {
                $faults[] = new LedgerFault('replaced_twice', "{$label}: it is replaced by ".$by->pluck('number')->implode(' and ').'. An estimate is replaced once.', self::at($old));
            }

            foreach ($by as $new) {
                if ($new->contact_id !== $old?->contact_id) {
                    $faults[] = new LedgerFault('replacement_differs', "{$new->number}: it replaces {$label}, and is not for the same contact.", self::at($new));
                }
            }
        }

        return $faults;
    }

    /**
     * Which came first, an answer or the replacement, is read from the moments
     * they were written, in seconds: the same second is no fault.
     *
     * @param  Collection<int, Estimate>  $estimates  by id
     * @param  Collection<int, Collection<int, Estimate>>  $replacing  the estimates that name an earlier one, by its id
     * @return list<LedgerFault>
     */
    private function answers(Collection $estimates, Collection $replacing): array
    {
        $faults = [];
        $answers = EstimateAnswer::query()->orderBy('id')->get();
        $this->answers = $answers->count();

        foreach ($answers as $answer) {
            $estimate = $estimates->get($answer->estimate_id);

            if ($estimate === null) {
                $faults[] = new LedgerFault('answer_without_estimate', "Answer {$answer->id}: the estimate it names is not there.", self::at(null));

                continue;
            }

            if (Dates::plain((string) $answer->answer_date) < Dates::plain((string) $estimate->estimate_date)) {
                $faults[] = new LedgerFault('answer_before_estimate', "{$estimate->number}: answer {$answer->id} is dated before it.", self::at($estimate));
            }

            $by = $replacing->get($estimate->id)?->first();

            if ($by !== null && $answer->recorded_at->greaterThan($by->issued_at)) {
                $faults[] = new LedgerFault('answer_after_replacement', "{$estimate->number}: answer {$answer->id} was recorded after {$by->number} replaced it.", self::at($estimate));
            }
        }

        return $faults;
    }

    /**
     * @param  Collection<int, Estimate>  $estimates  by id
     * @param  Collection<int, Collection<int, Estimate>>  $replacing  the estimates that name an earlier one, by its id
     * @return list<LedgerFault>
     */
    private function invoicings(Collection $estimates, Collection $replacing): array
    {
        $faults = [];
        $this->copied = EstimateInvoicing::query()->count();

        if ($this->copied === 0) {
            return [];
        }

        foreach (EstimateInvoicing::query()->whereNotIn('estimate_line_id', EstimateLine::query()->select('id'))->orderBy('id')->get() as $row) {
            $faults[] = new LedgerFault('invoicing_without_line', "Copy {$row->id}: the estimate line it names is not there.", self::at(null));
        }

        foreach ($estimates->chunk(500) as $some) {
            $places = $this->places->of($some->keys()->all());

            foreach (EstimateLine::query()->whereIn('id', array_keys($places))->orderBy('id')->get() as $line) {
                $standing = array_filter($places[$line->id], static fn (LinePlace $place): bool => $place->stands());
                $times = count(array_unique(array_map(static fn (LinePlace $place): string => $place->copied->request_key, $standing)));
                $where = "{$estimates->get($line->estimate_id)?->number}: line {$line->line_no}";
                $words = implode(' and ', array_map(static fn (LinePlace $place): string => $place->words(), $standing));

                if (count($standing) > $times) {
                    $faults[] = new LedgerFault('line_counted_twice', "{$where} is on {$words}, and was not taken again.", self::at($estimates->get($line->estimate_id), $line->line_no));
                }

                if ($standing !== [] && $replacing->has($line->estimate_id)) {
                    $faults[] = new LedgerFault('replaced_once_invoiced', "{$where} is on {$words}, and the estimate was replaced.", self::at($estimates->get($line->estimate_id), $line->line_no));
                }
            }
        }

        return $faults;
    }

    /** @return list<LedgerFault> */
    private static function newCustomers(): array
    {
        $faults = [];

        foreach (HistoryEntry::query()->where('action', Action::CONTACT_BECAME_CUSTOMER)->orderBy('id')->get() as $line) {
            $invoice = $line->new_values['invoice_id'] ?? null;

            if (! Invoice::query()->whereKey($invoice)->where('contact_id', $line->subject_id)->exists()) {
                $faults[] = new LedgerFault('customer_by_no_invoice', "Contact {$line->subject_id}: the history says invoice ".($line->new_values['number'] ?? '?').' made it a customer, and that invoice is not there or is for someone else.', new FaultPlace('contact', $line->subject_id, Contact::query()->find($line->subject_id)?->name));
            }
        }

        return $faults;
    }

    /** An estimate, or one that is not there. */
    private static function at(?Estimate $estimate, ?int $line = null): FaultPlace
    {
        return new FaultPlace('estimate', $estimate?->id, $estimate?->number, line: $line);
    }

    /**
     * @param  array<int, string>  $numbers  estimate id => number, in the order they were given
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

        foreach ($numbers as $id => $number) {
            $given = $digits($number);

            if ($given < $next) {
                $faults[] = new LedgerFault('number_repeated', "{$number}: it was given after ".$words($next - 1).', so its number was used before or is out of order.', new FaultPlace('estimate', $id, $number));

                continue;
            }

            if ($given > $next && ! isset($setTo[$given])) {
                $faults[] = new LedgerFault('number_left_out', "{$number}: the number before it is not there. ".$words($next).' was the next one.', new FaultPlace('estimate', $id, $number));
            }

            $next = $given + 1;
        }

        $sequence = Sequence::query()->where('key', DocumentNumbers::ESTIMATE)->value('next_number');

        if ((int) $sequence < $next) {
            $faults[] = new LedgerFault('next_number_used', 'The next estimate would be '.$words((int) $sequence).', which is given already.', self::at(null));
        }

        return $faults;
    }
}
