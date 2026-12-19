<?php

namespace App\Ledger\Checks;

use App\Ledger\PostingCheck;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;

/** A contact a line names exists (not in the plan's list: without it the foreign key would refuse with a database error). */
final class ContactsExist implements PostingCheck
{
    public function check(PostingContext $context): array
    {
        $refusals = [];

        foreach ($context->entry->lines as $index => $line) {
            if ($line->contactId !== null && ! isset($context->contacts[$line->contactId])) {
                $refusals[] = Refusal::of(Reasons::UNKNOWN_CONTACT, sprintf('Line %d names a contact that does not exist.', PostingContext::lineNo($index)), PostingContext::lineNo($index));
            }
        }

        return $refusals;
    }
}
