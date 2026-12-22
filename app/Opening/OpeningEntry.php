<?php

namespace App\Opening;

use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Posting;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use Illuminate\Support\Facades\DB;

/**
 * The opening entry (the framework plan's section G): one entry of the kind
 * "opening", numbered from its own sequence (OB-0001), posted through Posting
 * with the source ("opening", 0, "posted"); its date is the books' start
 * date. Only what posting needs is here: the form, with its totals and the
 * opening balance equity choice, is OpeningBalances, and the CSV trial
 * balance with its preview is OpeningCsv; both post through here.
 *
 * Correcting it: while its date is open, it is reversed and entered again
 * (correct()); after its date is in closed books, Reversal refuses
 * (opening_entry_locked) and corrections are ordinary journal entries.
 *
 * An entry made again after a reversal cannot reuse the first one's source
 * (the same source event posts once), so its source id is the id of the
 * opening entry it replaces: ("opening", 0, "posted") for the first, then
 * ("opening", <the reversed entry's id>, "posted"). Entering again while an
 * opening entry stands returns that entry, as posting the same source does.
 */
final class OpeningEntry
{
    public const KIND = 'opening';

    public const SOURCE_TYPE = 'opening';

    public const EVENT = 'posted';

    public function __construct(
        private readonly Posting $posting,
        private readonly Reversal $reversal,
    ) {}

    /**
     * Post the opening entry, or return the one that stands.
     *
     * @param  list<LineInput>  $lines
     *
     * @throws Refused
     */
    public function enter(string $date, array $lines, string $memo = 'Opening balances'): LedgerEntry
    {
        return DB::transaction(fn (): LedgerEntry => $this->posting->post(new EntryInput(
            new Source(self::SOURCE_TYPE, $this->replaces(), self::EVENT),
            $date,
            $memo,
            self::KIND,
            $lines,
        )));
    }

    /** The opening entry that stands (posted and not reversed), or null. */
    public function current(): ?LedgerEntry
    {
        return LedgerEntry::query()->where('kind', self::KIND)->whereDoesntHave('reversedBy')->orderByDesc('id')->first();
    }

    /**
     * Hold what a correction posts to, before it reads the lock date or posts
     * its first entry: the contacts the standing entry and the new lines name,
     * then the ledger (Posting::hold()). Inside a transaction.
     *
     * @param  list<LineInput>  $lines
     */
    public function hold(LedgerEntry $current, array $lines): void
    {
        $this->posting->hold([
            ...LedgerLine::query()->where('entry_id', $current->id)->whereNotNull('contact_id')->pluck('contact_id')->map(static fn (mixed $id): int => (int) $id)->all(),
            ...array_map(static fn (LineInput $line): ?int => $line->contactId, $lines),
        ]);
    }

    /**
     * Correct the opening entry while its date is open: reverse the one that
     * stands (dated $reversalDate, its own date by default) and enter the
     * corrected one, together. Returns the new opening entry.
     *
     * @param  list<LineInput>  $lines
     *
     * @throws Refused nothing was written (opening_entry_locked once its date is closed)
     */
    public function correct(string $date, array $lines, string $memo = 'Opening balances, corrected', ?string $reversalDate = null): LedgerEntry
    {
        return DB::transaction(function () use ($date, $lines, $memo, $reversalDate): LedgerEntry {
            $current = $this->current() ?? throw new \LogicException('There is no opening entry to correct; enter one.');
            $this->hold($current, $lines);
            $this->reversal->reverse($current, $reversalDate ?? (string) $current->entry_date, "Reverses the opening entry {$current->number}, to enter it again");

            return $this->enter($date, $lines, $memo);
        });
    }

    /** The id of the newest reversed opening entry (the one a new entry replaces), or 0 for the first. */
    private function replaces(): int
    {
        return (int) (LedgerEntry::query()->where('kind', self::KIND)->whereHas('reversedBy')->orderByDesc('id')->value('id') ?? 0);
    }
}
