<?php

namespace App\Ledger;

/**
 * One rule an entry must keep to post. Posting runs every registered check
 * (PostingChecks) inside its transaction and refuses the entry, writing
 * nothing, when any check gives a refusal; it reports every refusal that
 * applied. A check only reads.
 */
interface PostingCheck
{
    /** @return list<Refusal> none when the entry keeps to the rule */
    public function check(PostingContext $context): array;
}
