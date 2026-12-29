<?php

namespace App\Estimates;

use App\Ledger\Dates;
use App\Models\Estimate;
use App\Models\EstimateAnswer;

/**
 * What an estimate reads, now or at the end of a day (EstimateReader), and
 * what may be done with it.
 *
 * The answer recorded last is here whatever the word is: a replaced estimate
 * that was accepted before still shows that it was.
 *
 * What is invoiced and what is left are before tax and at the estimate's own
 * amounts: a line taken is taken whole, whatever was typed over in the draft
 * (R211), and once, however often it was taken (R212). They are given whatever
 * the word is; whether anything can still be invoiced is mayBeInvoiced()'s to
 * say, and a page shows no rest where it can't (R227).
 */
final readonly class EstimateReading
{
    /** @param list<EstimateLineReading> $lines in the estimate's order, each with where it went */
    public function __construct(
        public Estimate $estimate,
        public EstimateState $state,
        /** The estimate that replaced it, if one did. */
        public ?Estimate $replacedBy,
        /** The answer recorded last, if there is one. */
        public ?EstimateAnswer $answer,
        public array $lines,
    ) {}

    /** The estimate's total before tax, in cents. */
    public function beforeTax(): int
    {
        return $this->estimate->subtotal_minor;
    }

    /** The lines that count as invoiced, those only on a draft included. */
    public function invoicedSoFar(): int
    {
        return $this->sumOf(static fn (EstimateLineReading $line): bool => $line->isInvoiced());
    }

    /** How much of that is only on invoice drafts, not issued yet. */
    public function ofItOnDrafts(): int
    {
        return $this->sumOf(static fn (EstimateLineReading $line): bool => $line->isOnlyOnADraft());
    }

    /** The lines that are on no invoice and no draft, whether or not they may still be invoiced. */
    public function rest(): int
    {
        return $this->beforeTax() - $this->invoicedSoFar();
    }

    /** @return list<EstimateLineReading> */
    public function invoicedLines(): array
    {
        return array_values(array_filter($this->lines, static fn (EstimateLineReading $line): bool => $line->isInvoiced()));
    }

    /** @param callable(EstimateLineReading): bool $counts */
    private function sumOf(callable $counts): int
    {
        return array_sum(array_map(static fn (EstimateLineReading $line): int => $counts($line) ? $line->line->amount_minor : 0, $this->lines));
    }

    /** "replaced by EST-0002", or the state's own word. */
    public function words(): string
    {
        return $this->replacedBy === null ? $this->state->value : "{$this->state->value} by {$this->replacedBy->number}";
    }

    /** The first day it was out of date, when it reads so: the day after its good-until date. */
    public function outOfDateSince(): ?string
    {
        return $this->state === EstimateState::OutOfDate ? Dates::addDays(Dates::plain((string) $this->estimate->good_until), 1) : null;
    }

    /** Whether an answer may be recorded, over an earlier one too: unless it is replaced. */
    public function mayBeAnswered(): bool
    {
        return $this->state !== EstimateState::Replaced;
    }

    /**
     * Whether a changed offer may take its place: unless one did already, or a
     * line of it is on an invoice or an invoice draft (R216).
     */
    public function mayBeReplaced(): bool
    {
        return $this->state !== EstimateState::Replaced && $this->invoicedLines() === [];
    }

    /**
     * Whether its lines may be copied to an invoice: with no answer, accepted
     * or out of date, and not when it is declined, withdrawn or replaced
     * (EstimateCopies). A line that is invoiced already needs its tick all the same.
     */
    public function mayBeInvoiced(): bool
    {
        return in_array($this->state, [EstimateState::Open, EstimateState::Accepted, EstimateState::OutOfDate], true);
    }
}
