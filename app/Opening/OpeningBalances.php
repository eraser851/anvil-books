<?php

namespace App\Opening;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use Illuminate\Support\Facades\DB;

/**
 * Opening balances by form (the framework plan's section G, order step 9):
 * the start date and one line per account with a balance, Debit or Credit
 * (given here as LineInput, plus a debit and minus a credit), posted as the
 * one opening entry through OpeningEntry, and so through Posting with every
 * posting rule, the contact rule on receivables and payables included (the
 * owner's answer of December 18, 2026: no exemption).
 *
 * - totals() gives the two totals, the difference and the opening balance
 *   equity line on offer. It is never added by itself: enter() adds it only
 *   when given the difference the person saw and chose to put there, and
 *   refuses (difference_changed) if the lines now leave another.
 * - enter() refuses, nothing written: an opening entry already standing
 *   (opening_entry_exists; the same date and lines again is a retry and
 *   returns it), an entry already posted before the start date
 *   (entries_before_start), and whatever posting refuses, out of balance in
 *   the mockups' words.
 * - correct() reverses the standing opening entry and enters the new one, in
 *   one transaction, while its date is open; once the books are closed
 *   through it, opening_entry_locked, and corrections are ordinary journal
 *   entries. state() says which, before anyone tries.
 */
final class OpeningBalances
{
    public function __construct(
        private readonly OpeningEntry $opening,
        private readonly Lock $lock,
    ) {}

    /**
     * @param  list<LineInput>  $lines
     */
    public function totals(array $lines): OpeningTotals
    {
        $debits = Money::zero();
        $credits = Money::zero();

        foreach ($lines as $line) {
            $amount = Money::ofMinor($line->amountMinor);
            $amount->isNegative() ? $credits = $credits->minus($amount) : $debits = $debits->plus($amount);
        }

        $difference = $debits->minus($credits);
        $account = $difference->isZero() ? null : LedgerAccount::query()->where('role', 'opening_balance_equity')->first();

        return new OpeningTotals(
            $debits,
            $credits,
            $difference,
            $account === null ? null : new LineInput($account->id, $difference->negated()),
            $account,
        );
    }

    /**
     * Post the opening entry. $equityDifference is the difference the person
     * chose to put in opening balance equity (as totals() gave it), or null
     * to post the lines as they are.
     *
     * @param  list<LineInput>  $lines
     *
     * @throws Refused nothing was written
     */
    public function enter(string $date, array $lines, string $memo = 'Opening balances', ?Money $equityDifference = null): LedgerEntry
    {
        Dates::require($date);

        return DB::transaction(function () use ($date, $lines, $memo, $equityDifference): LedgerEntry {
            $lines = $this->withEquity($lines, $equityDifference);
            $current = $this->opening->current();

            if ($current !== null) {
                if (Dates::plain($current->entry_date) === $date && $this->sameLines($current, $lines)) {
                    return $current;
                }

                throw Refused::because(Reasons::OPENING_ENTRY_EXISTS, "The books already have an opening entry, {$current->number}, dated ".Dates::words(Dates::plain($current->entry_date)).'. Correct it instead of entering another.');
            }

            $this->refuseEntriesBefore($date);

            return $this->posting(fn (): LedgerEntry => $this->opening->enter($date, $lines, $memo), $lines);
        });
    }

    /**
     * Correct the opening entry while its date is open: reverse the one that
     * stands (dated its own date, or $reversalDate) and enter these lines.
     * The same date and lines as the standing entry change nothing.
     *
     * @param  list<LineInput>  $lines
     *
     * @throws Refused nothing was written
     */
    public function correct(string $date, array $lines, string $memo = 'Opening balances, corrected', ?Money $equityDifference = null, ?string $reversalDate = null): LedgerEntry
    {
        Dates::require($date);

        return DB::transaction(function () use ($date, $lines, $memo, $equityDifference, $reversalDate): LedgerEntry {
            $lines = $this->withEquity($lines, $equityDifference);
            $current = $this->opening->current() ?? throw Refused::because(Reasons::NO_OPENING_ENTRY, 'There is no opening entry to correct; enter one.');

            // Before the lock date is read: a close, which holds the ledger, writes the next row after the one read.
            $this->opening->hold($current, $lines);
            $locked = $this->lockedRefusal($current);

            if ($locked !== null) {
                throw new Refused([$locked]);
            }

            if (Dates::plain($current->entry_date) === $date && $this->sameLines($current, $lines)) {
                return $current;
            }

            $this->refuseEntriesBefore($date);

            return $this->posting(fn (): LedgerEntry => $this->opening->correct($date, $lines, $memo, $reversalDate), $lines);
        });
    }

    /**
     * The opening entry as it stands, and whether it may still be corrected.
     *
     * @return array{entry: LedgerEntry|null, start_date: string|null, correctable: bool, refusal: Refusal|null}
     */
    public function state(): array
    {
        $current = $this->opening->current();
        $refusal = $current === null ? null : $this->lockedRefusal($current);

        return [
            'entry' => $current,
            'start_date' => $current === null ? null : Dates::plain($current->entry_date),
            'correctable' => $current !== null && $refusal === null,
            'refusal' => $refusal,
        ];
    }

    /**
     * The lines, with the opening balance equity line added when the person
     * chose the difference they now leave.
     *
     * @param  list<LineInput>  $lines
     * @return list<LineInput>
     *
     * @throws Refused difference_changed, no_opening_balance_equity
     */
    private function withEquity(array $lines, ?Money $equityDifference): array
    {
        if ($equityDifference === null) {
            return $lines;
        }

        $totals = $this->totals($lines);

        if ($totals->isBalanced() || ! $totals->difference->equals($equityDifference)) {
            throw Refused::because(Reasons::DIFFERENCE_CHANGED, sprintf(
                'The lines now leave %s, not the %s chosen for opening balance equity. Check the lines and choose again.',
                $totals->isBalanced() ? 'no difference' : 'a difference of '.$totals->difference->abs()->formatUnsigned(),
                $equityDifference->abs()->formatUnsigned(),
            ));
        }

        if ($totals->offer === null) {
            throw Refused::because(Reasons::NO_OPENING_BALANCE_EQUITY);
        }

        return [...$lines, $totals->offer];
    }

    /**
     * Post, and say "out of balance" as the opening form does.
     *
     * @param  callable(): LedgerEntry  $post
     * @param  list<LineInput>  $lines
     */
    private function posting(callable $post, array $lines): LedgerEntry
    {
        try {
            return $post();
        } catch (Refused $refused) {
            $totals = $this->totals($lines);

            throw new Refused(array_map(
                static fn (Refusal $refusal): Refusal => $refusal->reason === Reasons::UNBALANCED ? new Refusal(Reasons::UNBALANCED, $totals->sentence()) : $refusal,
                $refused->refusals(),
            ), $refused->existing());
        }
    }

    /** @throws Refused entries_before_start */
    private function refuseEntriesBefore(string $date): void
    {
        $openingIds = LedgerEntry::query()->where('kind', OpeningEntry::KIND)->pluck('id')->all();

        $first = LedgerEntry::query()
            ->where('kind', '!=', OpeningEntry::KIND)
            ->where('entry_date', '<', $date)
            // A reversal of an earlier opening entry goes with it.
            ->where(static fn ($query) => $query->whereNull('reverses_entry_id')->orWhereNotIn('reverses_entry_id', $openingIds === [] ? [0] : $openingIds))
            ->orderBy('entry_date')
            ->orderBy('id')
            ->first();

        if ($first !== null) {
            throw Refused::because(Reasons::ENTRIES_BEFORE_START, sprintf(
                '%s is dated %s, before the start date %s. The start date must be on or before the first entry.',
                $first->number,
                Dates::words(Dates::plain($first->entry_date)),
                Dates::words($date),
            ));
        }
    }

    private function lockedRefusal(LedgerEntry $current): ?Refusal
    {
        $through = $this->lock->closedThrough();
        $date = Dates::plain($current->entry_date);

        if ($through === null || $date > $through) {
            return null;
        }

        return Refusal::of(Reasons::OPENING_ENTRY_LOCKED, sprintf(
            '%s is in closed books (closed through %s), so the opening entry can\'t be reversed now. Correct an opening balance with an ordinary journal entry, dated in open books.',
            Dates::words($date),
            Dates::words($through),
        ));
    }

    /** @param list<LineInput> $lines */
    private function sameLines(LedgerEntry $entry, array $lines): bool
    {
        $posted = LedgerLine::query()->where('entry_id', $entry->id)->orderBy('line_no')->get()
            ->map(static fn (LedgerLine $line): array => [$line->account_id, $line->amount_minor, $line->contact_id, $line->memo])
            ->all();

        $codes = LedgerAccount::query()->pluck('id', 'code')->all();
        $asked = array_map(static fn (LineInput $line): array => [
            is_int($line->account) ? $line->account : ($codes[$line->account] ?? null),
            $line->amountMinor,
            $line->contactId,
            $line->memo,
        ], $lines);

        return $posted === $asked;
    }
}
