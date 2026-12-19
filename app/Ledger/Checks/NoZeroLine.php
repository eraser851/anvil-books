<?php

namespace App\Ledger\Checks;

use App\Ledger\PostingCheck;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;

/** No line is $0.00 (section E; the guard pack's CHECK holds it on MySQL and MariaDB too). */
final class NoZeroLine implements PostingCheck
{
    public function check(PostingContext $context): array
    {
        $refusals = [];

        foreach ($context->entry->lines as $index => $line) {
            if ($line->amountMinor === 0) {
                $refusals[] = Refusal::of(Reasons::ZERO_AMOUNT, sprintf('Line %d is $0.00; every line moves an amount.', PostingContext::lineNo($index)), PostingContext::lineNo($index));
            }
        }

        return $refusals;
    }
}
