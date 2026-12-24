<?php

namespace App\Banking;

use App\Ledger\PostingCheck;
use App\Ledger\PostingContext;
use App\Ledger\Reversal;

/**
 * EntriesAtTheBank asked by the posting, of every reversal (the bank import
 * plan's section J): this is what no door gets round. A posting names the
 * entry it reverses by reverses_entry_id, or by a source of type
 * "ledger_entry"; both are read, as EntriesCorrectedFromTheirDocument reads
 * them.
 */
final class ReversalsAtTheBank implements PostingCheck
{
    public function __construct(private readonly EntriesAtTheBank $bank) {}

    public function check(PostingContext $context): array
    {
        $entry = $context->entry;
        $target = $entry->reversesEntryId ?? ($entry->source->type === Reversal::SOURCE_TYPE ? $entry->source->id : null);

        return $target === null ? [] : $this->bank->holding($target, true);
    }
}
