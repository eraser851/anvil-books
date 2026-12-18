<?php

namespace App\Ledger\Checks;

use App\Ledger\PostingCheck;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;

/** Nothing dated on or before the lock date posts, a reversal included (sections E and F). */
final class NotInClosedBooks implements PostingCheck
{
    public function check(PostingContext $context): array
    {
        if ($context->closedThrough === null || $context->entry->date > $context->closedThrough) {
            return [];
        }

        return [Refusal::of(Reasons::DATE_IN_CLOSED_BOOKS, sprintf(
            'The books are closed through %s; the %s is dated %s.',
            $context->closedThrough,
            $context->entry->reversesEntryId === null ? 'entry' : 'reversal',
            $context->entry->date,
        ))];
    }
}
