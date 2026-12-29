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
 * that was accepted before still shows that it was. What is invoiced of it and
 * what is left are not here: the plan's order step 5 adds them.
 */
final readonly class EstimateReading
{
    public function __construct(
        public Estimate $estimate,
        public EstimateState $state,
        /** The estimate that replaced it, if one did. */
        public ?Estimate $replacedBy,
        /** The answer recorded last, if there is one. */
        public ?EstimateAnswer $answer,
    ) {}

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
     * Whether a changed offer may take its place: unless one did already.
     * Order step 5 adds here that no line of it is on an invoice or an invoice draft.
     */
    public function mayBeReplaced(): bool
    {
        return $this->state !== EstimateState::Replaced;
    }

    /**
     * Whether its lines may be copied to an invoice: with no answer, accepted
     * or out of date, and not when it is declined, withdrawn or replaced.
     * Nothing copies them yet (order step 5).
     */
    public function mayBeInvoiced(): bool
    {
        return in_array($this->state, [EstimateState::Open, EstimateState::Accepted, EstimateState::OutOfDate], true);
    }
}
