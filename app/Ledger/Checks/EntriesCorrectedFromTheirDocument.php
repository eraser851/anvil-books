<?php

namespace App\Ledger\Checks;

use App\Ledger\EntrySources;
use App\Ledger\PostingCheck;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Reversal;
use App\Models\LedgerEntry;

/**
 * An entry a registered source posted (an invoice, a credit note, a payment, a
 * refund, a write-off: App\Ledger\EntrySources) is corrected from its
 * document, never reversed on its own. So the
 * ledger refuses (entry_from_document), with nothing written:
 *  - a reversal of such an entry, unless the source's own correction is
 *    reversing that very entry now (EntrySources::mayReverse(): for invoicing,
 *    only DocumentVoids while it writes the document's void);
 *  - a reversal of such an entry's reversal (it would undo a void behind the
 *    document's back).
 * A posting names the entry it reverses by reverses_entry_id, or by a source of
 * type "ledger_entry" (Reversal's own); both are read, so a reversal posted
 * straight through Posting is held to the same rule. Entries of the ledger's
 * own (journal entries, the opening entry, their reversals) are untouched:
 * their sources are not registered.
 */
final class EntriesCorrectedFromTheirDocument implements PostingCheck
{
    public function __construct(private readonly EntrySources $sources) {}

    public function check(PostingContext $context): array
    {
        $entry = $context->entry;
        $targetId = $entry->reversesEntryId ?? ($entry->source->type === Reversal::SOURCE_TYPE ? $entry->source->id : null);

        if ($targetId === null) {
            return [];
        }

        $target = LedgerEntry::query()->find($targetId, ['id', 'number', 'source_type', 'source_id', 'reverses_entry_id']);

        if ($target === null) {
            return [];
        }

        if ($this->sources->isRegistered($target->source_type)) {
            if ($this->sources->mayReverse((string) $target->source_type, $target->id)) {
                return [];
            }

            $source = $this->sources->describe([$target])[$target->id] ?? null;
            $by = $source === null ? 'a document' : lcfirst(trim($source['before'].' '.$source['name']));
            $fix = $source !== null && str_contains($source['correctedBy'], 'undo') ? 'undo it there' : 'void it there';

            return [Refusal::of(Reasons::ENTRY_FROM_DOCUMENT, "{$target->number} was posted by {$by}, so it is corrected from the document: {$fix}.")];
        }

        if ($target->reverses_entry_id !== null) {
            $original = LedgerEntry::query()->find($target->reverses_entry_id, ['id', 'number', 'source_type', 'source_id', 'reverses_entry_id']);

            if ($original !== null && $this->sources->isRegistered($original->source_type)) {
                $source = $this->sources->describe([$original])[$original->id] ?? null;
                $by = $source === null ? 'a document' : lcfirst(trim($source['before'].' '.$source['name']));

                return [Refusal::of(Reasons::ENTRY_FROM_DOCUMENT, "{$target->number} turned around {$original->number}, which {$by} posted: a void stands and is not reversed. Correct it from the document.")];
            }
        }

        return [];
    }
}
