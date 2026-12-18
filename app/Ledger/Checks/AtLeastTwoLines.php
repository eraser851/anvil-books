<?php

namespace App\Ledger\Checks;

use App\Ledger\PostingCheck;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;

/** An entry has at least two lines (section E). */
final class AtLeastTwoLines implements PostingCheck
{
    public function check(PostingContext $context): array
    {
        $count = count($context->entry->lines);

        return $count >= 2 ? [] : [Refusal::of(Reasons::FEWER_THAN_TWO_LINES, $count === 0
            ? 'The entry has no lines; it needs at least two.'
            : 'The entry has one line; it needs at least two.')];
    }
}
