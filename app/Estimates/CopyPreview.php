<?php

namespace App\Estimates;

use App\Ledger\Refusal;

/**
 * What copying lines of an estimate to an invoice draft now would do
 * (EstimateCopies::preview()), for the page where the lines are chosen: the
 * estimate with each line and where it is, what is invoiced and left, the lines
 * chosen, the day the draft would be dated, and every reason it would be refused.
 */
final readonly class CopyPreview
{
    /**
     * @param  list<int>  $chosen  line numbers, in the estimate's order; as the page opens, every line that is left
     * @param  list<Refusal>  $refusals  one that is about a line has its number
     */
    public function __construct(
        public EstimateReading $reading,
        public array $chosen,
        public string $date,
        public array $refusals,
    ) {}

    public function canCopy(): bool
    {
        return $this->refusals === [] && $this->chosen !== [];
    }

    /** Whether the page has the tick that takes a line again: only when a line counts as invoiced. */
    public function offersTheTick(): bool
    {
        return array_filter($this->reading->lines, static fn (EstimateLineReading $line): bool => $line->isInvoiced()) !== [];
    }
}
