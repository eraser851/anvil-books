<?php

namespace App\Opening;

use Anvil\Core\Money;
use App\Ledger\LineInput;
use App\Models\LedgerAccount;

/**
 * The opening lines' two totals and what is left between them, and the line
 * the form offers to make them balance (the framework plan's section G, and
 * the owner's answer of December 18, 2026: the difference is offered, never
 * filled in by itself).
 *
 * The difference is the debits less the credits: above zero, the credits are
 * short. The offer, when the lines do not balance and an account holds the
 * opening balance equity role, is one line on that account for the
 * difference, on the side that balances the entry; it is added only when the
 * person chooses it (OpeningBalances::enter() with the difference they saw).
 */
final readonly class OpeningTotals
{
    public function __construct(
        public Money $debits,
        public Money $credits,
        public Money $difference,
        public ?LineInput $offer,
        public ?LedgerAccount $offerAccount,
    ) {}

    public function isBalanced(): bool
    {
        return $this->difference->isZero();
    }

    /**
     * What the form says about the totals, in the mockups' words: "Balanced:
     * debits equal credits." or "The lines don't balance: credits are
     * $31,367.60 short. Put the difference in 3900 Opening balance equity, or
     * correct the lines."
     */
    public function sentence(): string
    {
        if ($this->isBalanced()) {
            return 'Balanced: debits equal credits.';
        }

        $short = sprintf('The lines don\'t balance: %s are %s short.', $this->difference->isPositive() ? 'credits' : 'debits', $this->difference->abs()->formatUnsigned());

        return $this->offerAccount === null
            ? $short.' Correct the lines.'
            : $short." Put the difference in {$this->offerAccount->code} {$this->offerAccount->name}, or correct the lines.";
    }
}
