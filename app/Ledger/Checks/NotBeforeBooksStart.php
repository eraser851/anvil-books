<?php

namespace App\Ledger\Checks;

use App\Ledger\PostingCheck;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;

/**
 * Only the opening entry may be dated before the books' start date, the date
 * of the opening entry (section E). Before any opening entry is posted there
 * is no start date and this check passes.
 */
final class NotBeforeBooksStart implements PostingCheck
{
    public function check(PostingContext $context): array
    {
        if ($context->entry->kind === 'opening' || $context->booksStart === null || $context->entry->date >= $context->booksStart) {
            return [];
        }

        return [Refusal::of(Reasons::BEFORE_BOOKS_START, sprintf(
            'The books start on %s, the date of the opening entry; this entry is dated %s.',
            $context->booksStart,
            $context->entry->date,
        ))];
    }
}
