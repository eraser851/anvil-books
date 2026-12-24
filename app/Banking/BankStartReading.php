<?php

namespace App\Banking;

use App\Models\BankStart;
use App\Models\BankStartItem;
use App\Models\BankStartRemoval;
use App\Models\LedgerLine;
use Illuminate\Database\Eloquent\Builder;

/**
 * What an account's bank start settles and what it leaves open (the bank
 * import plan's section H; rulings R1, R12 and R19), asked in one place by
 * whatever needs it: matching, the statement's checks, voiding.
 *
 * A start settles a money line of its account that was in the books when it
 * was given (its entry's id is not past last_entry_id), is dated on or before
 * its date, and was not ticked. Everything else is open: a line dated later,
 * one posted later with an earlier date (so that it shows as outstanding
 * instead of slipping under the start), and the start's own items. Whether an
 * open one is matched is not asked here.
 *
 * It only reads, plainly unless told otherwise: with $locked, the rows that
 * decide are read with a shared lock, as BankMatchReading says. A writer asks
 * it once it holds the ledger.
 */
final class BankStartReading
{
    /** The account's bank start that stands, or null when none was given or it was taken off. */
    public function standing(int $accountId, bool $locked = false): ?BankStart
    {
        if ($locked) {
            $starts = BankStart::query()->where('account_id', $accountId)->orderByDesc('id')->sharedLock()->get();
            $off = $starts->isEmpty() ? [] : BankStartRemoval::query()->whereIn('bank_start_id', $starts->modelKeys())->orderBy('id')->sharedLock()->pluck('bank_start_id')->all();

            return $starts->first(static fn (BankStart $start): bool => ! in_array($start->id, $off));
        }

        return BankStart::query()->where('account_id', $accountId)->whereDoesntHave('removal')->orderByDesc('id')->first();
    }

    /** Where a money line stands against its account's bank start; open when the account has none. */
    public function at(LedgerLine $line, bool $locked = false): LineAtStart
    {
        $start = $this->standing($line->account_id, $locked);

        if ($start === null) {
            return LineAtStart::Open;
        }

        $item = BankStartItem::query()->where('bank_start_id', $start->id)->where('ledger_line_id', $line->id)
            ->when($locked, static fn (Builder $query) => $query->sharedLock())->first(['id']);

        if ($item !== null) {
            return LineAtStart::StartItem;
        }

        // What is left to ask is about the line and the start in hand, neither of which changes: a plain read will do.
        return $this->settledLines($start)->whereKey($line->id)->exists() ? LineAtStart::Settled : LineAtStart::Open;
    }

    /**
     * The money lines a start settles.
     *
     * @return Builder<LedgerLine>
     */
    public function settledLines(BankStart $start): Builder
    {
        return self::linesWhenGiven($start->account_id, $start->start_date, $start->last_entry_id)
            ->whereNotIn('id', self::tickedLines($start));
    }

    /**
     * The first standing start that settles a line of the entry, or null: such
     * an entry is not reversed while the start stands (R19). An entry has a
     * settled line on two accounts when it is a transfer between them.
     */
    public function settling(int $entryId, bool $locked = false): ?BankStart
    {
        foreach (LedgerLine::query()->where('entry_id', $entryId)->orderBy('line_no')->get() as $line) {
            if ($this->at($line, $locked) === LineAtStart::Settled) {
                return $this->standing($line->account_id, $locked);
            }
        }

        return null;
    }

    /**
     * Everything on the account the start does not settle, dated on or before a
     * day: the start's items, each standing for its money line or, for an old
     * item, for itself; then every other open money line. In date order, items
     * first on a day.
     *
     * @param  int|null  $lastEntryId  leave out what was posted after this entry (a finished statement's own mark), or null for everything
     * @return list<MoneyItem>
     */
    public function open(BankStart $start, string $through, ?int $lastEntryId = null): array
    {
        $open = [];

        foreach ($start->items()->with('ledgerLine')->get() as $item) {
            $open[] = MoneyItem::ofStartItem($item);
        }

        $lines = $this->openLines($start)
            ->where('entry_date', '<=', $through)
            ->when($lastEntryId !== null, static fn (Builder $query): Builder => $query->where('entry_id', '<=', $lastEntryId))
            ->orderBy('id')
            ->get();

        foreach ($lines as $line) {
            $open[] = MoneyItem::ofLine($line);
        }

        $open = array_values(array_filter($open, static fn (MoneyItem $item): bool => $item->date <= $through));

        // A stable sort: on one day the items stay first, then the lines as they were posted.
        usort($open, static fn (MoneyItem $a, MoneyItem $b): int => strcmp($a->date, $b->date));

        return $open;
    }

    /**
     * The money lines a start leaves open under their own name: every one it does not settle, but the lines ticked, whose
     * items stand for them (R12). The columns are named with their table, so the query can be joined.
     *
     * @return Builder<LedgerLine>
     */
    public function openLines(BankStart $start): Builder
    {
        return LedgerLine::query()
            ->where('ledger_lines.account_id', $start->account_id)
            ->where(static fn (Builder $query): Builder => $query->where('ledger_lines.entry_date', '>', $start->start_date)->orWhere('ledger_lines.entry_id', '>', $start->last_entry_id))
            ->whereNotIn('ledger_lines.id', self::tickedLines($start));
    }

    /**
     * An account's money lines up to a date, of the entries there were at a
     * mark: what the books' balance on a bank start is the sum of, and what
     * may be ticked on it.
     *
     * @return Builder<LedgerLine>
     */
    public static function linesWhenGiven(int $accountId, string $date, int $lastEntryId): Builder
    {
        return LedgerLine::query()->where('account_id', $accountId)->where('entry_date', '<=', $date)->where('entry_id', '<=', $lastEntryId);
    }

    /** @return Builder<BankStartItem> the ids of the lines ticked on a start (no NULL among them, which would make NOT IN say nothing) */
    private static function tickedLines(BankStart $start): Builder
    {
        return BankStartItem::query()->select('ledger_line_id')->where('bank_start_id', $start->id)->whereNotNull('ledger_line_id');
    }
}
