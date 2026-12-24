<?php

namespace App\Ledger;

use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use Illuminate\Support\Facades\DB;

/**
 * Reverses an entry (the framework plan's section E, with section F as
 * settled on December 18, 2026): a new entry, dated and described by the
 * person, with every line of the original turned around (accounts, contacts
 * and line memos kept), naming the entry it reverses. The original stays as it
 * was. It posts through Posting, so every posting rule holds, with the
 * source ("ledger_entry", the original's id, "reversed") and the kind
 * "reversal".
 *
 * Its own rules: the reversal is dated on or after the original
 * (reversal_before_original); it is dated in open books like any entry
 * (date_in_closed_books), so an entry in closed books is reversed by an entry
 * dated after the lock date; the opening entry cannot be reversed once its
 * date is in closed books (opening_entry_locked, section G); and an entry is
 * reversed once (already_reversed).
 *
 * Asking again for the same reversal (the same entry, date and memo: a retried
 * request or a double click) returns the reversal already posted and writes
 * nothing. Asking for a different reversal of an entry already reversed is
 * refused as already_reversed, and the refusal carries the reversal that
 * exists. Like Posting, it joins the caller's transaction when one is open.
 */
final class Reversal
{
    public const KIND = 'reversal';

    public const SOURCE_TYPE = 'ledger_entry';

    public const EVENT = 'reversed';

    public function __construct(private readonly Posting $posting) {}

    /**
     * Reverse an entry. The memo is the person's; when none is given it is
     * "Reverses J-0042".
     *
     * @throws Refused nothing was written
     */
    public function reverse(LedgerEntry|int $original, string $date, ?string $memo = null, ?string $batch = null): LedgerEntry
    {
        Dates::require($date);

        return DB::transaction(function () use ($original, $date, $memo, $batch): LedgerEntry {
            $original = $original instanceof LedgerEntry ? $original : LedgerEntry::query()->findOrFail($original);
            $memo ??= "Reverses {$original->number}";

            $reversal = $this->posting->post(
                new EntryInput(new Source(self::SOURCE_TYPE, $original->id, self::EVENT), $date, $memo, self::KIND, self::lines($original->id), $original->id),
                [$this->ownRules($original)],
                $batch,
            );

            if (! $reversal->wasRecentlyCreated && (Dates::plain($reversal->entry_date) !== $date || $reversal->memo !== $memo)) {
                throw Refused::because(Reasons::ALREADY_REVERSED, "{$original->number} was reversed already, by {$reversal->number}; an entry is reversed once.", $reversal);
            }

            return $reversal;
        });
    }

    /** @return list<LineInput> an entry's lines turned around: what its reversal posts, and what a question shows before it */
    public static function lines(int $entryId): array
    {
        return array_values(LedgerLine::query()->where('entry_id', $entryId)->orderBy('line_no')->get()
            ->map(static fn (LedgerLine $line): LineInput => new LineInput($line->account_id, -$line->amount_minor, $line->contact_id, $line->memo))
            ->all());
    }

    /** The rules of a reversal, run with the posting rules under the same lock. */
    private function ownRules(LedgerEntry $original): PostingCheck
    {
        return new class($original) implements PostingCheck
        {
            public function __construct(private readonly LedgerEntry $original) {}

            public function check(PostingContext $context): array
            {
                $refusals = [];
                $originalDate = Dates::plain($this->original->entry_date);

                if ($context->entry->date < $originalDate) {
                    $refusals[] = Refusal::of(Reasons::REVERSAL_BEFORE_ORIGINAL, "{$this->original->number} is dated {$originalDate}; its reversal cannot be dated earlier ({$context->entry->date}).");
                }

                if ($this->original->kind === 'opening' && $context->closedThrough !== null && $originalDate <= $context->closedThrough) {
                    $refusals[] = Refusal::of(Reasons::OPENING_ENTRY_LOCKED, "The books are closed through {$context->closedThrough}, which includes the start date {$originalDate}: correct the opening entry with ordinary entries.");
                }

                $reversedBy = LedgerEntry::query()->where('reverses_entry_id', $this->original->id)->value('number');

                if ($reversedBy !== null) {
                    $refusals[] = Refusal::of(Reasons::ALREADY_REVERSED, "{$this->original->number} was reversed already, by {$reversedBy}; an entry is reversed once.");
                }

                return $refusals;
            }
        };
    }
}
