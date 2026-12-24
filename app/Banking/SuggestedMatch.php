<?php

namespace App\Banking;

/** One answer Books proposes: these bank lines are these lines in the books. A person confirms it or does not. */
final readonly class SuggestedMatch
{
    /**
     * @param  list<int>  $bankLineIds
     * @param  list<int>  $ledgerLineIds
     * @param  list<int>  $startItemIds
     * @param  bool  $only  whether none of its lines, on either side, has another answer: only then may it be in a list to confirm together
     */
    public function __construct(
        public array $bankLineIds,
        public array $ledgerLineIds,
        public array $startItemIds,
        public SuggestionReason $reason,
        public bool $only,
    ) {}
}
