<?php

namespace App\Ledger\Checks;

use Anvil\Core\Money;
use App\Ledger\PostingCheck;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;

/** The lines add up to exactly zero: debits equal credits (section E). The sum is worked out with Money, never a float. */
final class LinesBalance implements PostingCheck
{
    public function check(PostingContext $context): array
    {
        $total = Money::sum(array_map(static fn ($line): Money => Money::ofMinor($line->amountMinor), $context->entry->lines));

        if ($total->isZero()) {
            return [];
        }

        return [Refusal::of(Reasons::UNBALANCED, sprintf(
            'The lines do not add up to zero: the %s are %s more than the %s.',
            $total->isPositive() ? 'debits' : 'credits',
            $total->abs()->format(),
            $total->isPositive() ? 'credits' : 'debits',
        ))];
    }
}
