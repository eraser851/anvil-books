<?php

namespace App\Estimates;

use App\Models\EstimateLine;

/**
 * One line of an estimate and where it went (EstimateReading::$lines): the
 * drafts and invoices it is on, and the void invoices it was on and counts for
 * no longer.
 */
final readonly class EstimateLineReading
{
    /**
     * @param  list<LinePlace>  $on  where it stands, in the order it was copied; more than one when it was taken again
     * @param  list<LinePlace>  $void  the void invoices it was on
     */
    public function __construct(public EstimateLine $line, public array $on, public array $void) {}

    /** Whether it counts as invoiced: from its copy to a draft, until that is discarded or its invoice is void. */
    public function isInvoiced(): bool
    {
        return $this->on !== [];
    }

    /** Whether it counts and no invoice is issued for it yet. */
    public function isOnlyOnADraft(): bool
    {
        return $this->isInvoiced() && array_filter($this->on, static fn (LinePlace $place): bool => $place->invoice !== null) === [];
    }

    /** "INV-1062 and an invoice draft of February 26, 2028". */
    public function words(): string
    {
        return implode(' and ', array_map(static fn (LinePlace $place): string => $place->words(), $this->on));
    }
}
