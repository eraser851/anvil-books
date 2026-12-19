<?php

namespace App\Ledger;

use Anvil\Core\Clock;
use App\History\Action;
use App\History\History;
use App\Models\Sequence;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Gives numbers from a sequence (the framework plan's F12): gapless and never
 * reused per sequence, optionally restarting each fiscal year. Public: the
 * ledger numbers its entries here, and later documents (invoices, bills) will
 * number themselves here too, inside their own database transaction.
 *
 * A number is taken inside a database transaction: the caller's, when one is
 * open (a nested call is a savepoint, never a commit), otherwise its own. The
 * sequence's row is locked first (lockForUpdate on MySQL and MariaDB; SQLite
 * lets one writer in at a time), so two takers wait for each other, and if the
 * transaction is rolled back the number goes back with it: no gap. The unique
 * key on (key, year) stops a row being made twice, and the unique key on an
 * entry's number stops a number being used twice whatever happens here.
 */
final class Numbering
{
    public function __construct(
        private readonly Sequences $sequences,
        private readonly FiscalYear $fiscalYear,
    ) {}

    /**
     * Take the next number of a sequence. For a sequence that restarts each
     * fiscal year, the year is the one $date falls in (today when no date is given).
     */
    public function next(string $key, ?string $date = null): string
    {
        return DB::transaction(function () use ($key, $date): string {
            $sequence = $this->hold($key, $this->yearFor($key, $date));
            $number = $sequence->next_number;

            $sequence->next_number = $number + 1;
            $sequence->updated_at = Clock::utc();
            $sequence->save();

            return $sequence->format($number);
        });
    }

    /** The largest next number a sequence can be set to. */
    public const MAX_NEXT = 999999999;

    /**
     * Set the next number of a document's sequence forward (the invoicing
     * plan's section C): a business moving in continues its own numbers. Only
     * forward, past every number already given, so a number is never used
     * twice; setting the number it already has changes nothing and writes
     * nothing. Refused for the sequences that number ledger entries (their
     * numbers have no gaps, and the ledger check says so). One history line.
     * Joins the caller's transaction when one is open. For a sequence that
     * restarts each fiscal year, the year is the one $date falls in.
     *
     * @throws Refused nothing was written
     */
    public function setNext(string $key, int $next, ?string $date = null): Sequence
    {
        $this->sequences->definition($key);

        if (in_array($key, $this->sequences->forEntries(), true)) {
            throw Refused::because(Reasons::SEQUENCE_NOT_SETTABLE);
        }

        return DB::transaction(function () use ($key, $next, $date): Sequence {
            $sequence = $this->hold($key, $this->yearFor($key, $date));
            $before = $sequence->next_number;

            if ($next === $before) {
                return $sequence;
            }

            if ($next < $before || $next > self::MAX_NEXT) {
                throw Refused::because(Reasons::NEXT_NUMBER_NOT_FORWARD, $next > self::MAX_NEXT
                    ? sprintf('The next number is at most %s.', number_format(self::MAX_NEXT))
                    : sprintf('The next number can only move forward: %s is the next one now, and every number before it may have been given.', $sequence->format($before)));
            }

            $sequence->next_number = $next;
            $sequence->updated_at = Clock::utc();
            $sequence->save();

            History::record(Action::SEQUENCE_NEXT_SET, Action::SUBJECT_SEQUENCE, $sequence->id,
                ['key' => $key, 'year' => $sequence->year, 'next' => $sequence->format($before)],
                ['key' => $key, 'year' => $sequence->year, 'next' => $sequence->format($next)]);

            return $sequence;
        });
    }

    /** The number the next call would give, without taking it (for a screen; never for posting). */
    public function peek(string $key, ?string $date = null): string
    {
        $definition = $this->sequences->definition($key);
        $year = $this->yearFor($key, $date);
        $next = Sequence::query()->where('key', $key)->where('year', $year)->value('next_number');

        return (new Sequence(['prefix' => $definition['prefix'], 'padding' => $definition['padding'], 'yearly' => $definition['yearly'], 'year' => $year]))->format((int) ($next ?? 1));
    }

    /**
     * Lock the ledger for writing, until the open transaction ends: every
     * posting, reversal and change of the lock date holds it first, so they
     * happen one at a time and each sees the one before it (the fingerprint
     * chain needs the previous entry; a close must not pass a posting dated in
     * the month it closes). The lock is the journal sequence's row, which never
     * restarts. Must be called inside a transaction.
     *
     * A document that also numbers itself takes its own number first and then
     * posts, so every writer locks in the same order.
     */
    public function holdLedger(): void
    {
        $this->hold(Sequences::JOURNAL, 0);
    }

    /**
     * Lock a sequence's row without taking a number, until the open
     * transaction ends: a writer of a document table whose rows take no
     * number from that sequence (a carried-in invoice) holds it as the
     * writers that do take one hold it, so they happen one at a time. Must be
     * called inside a transaction.
     */
    public function holdSequence(string $key, ?string $date = null): void
    {
        $this->hold($key, $this->yearFor($key, $date));
    }

    /** The sequence's row for the year, locked; made when it is first used. */
    private function hold(string $key, int $year): Sequence
    {
        $found = $this->locked($key, $year);

        if ($found !== null) {
            return $found;
        }

        $definition = $this->sequences->definition($key);

        try {
            // A savepoint, so a row made at the same moment by another writer leaves this transaction usable.
            DB::transaction(static function () use ($key, $year, $definition): void {
                Sequence::query()->create([
                    'key' => $key,
                    'prefix' => $definition['prefix'],
                    'next_number' => 1,
                    'padding' => $definition['padding'],
                    'yearly' => $definition['yearly'],
                    'year' => $year,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Another writer made it first: use theirs.
        }

        return $this->locked($key, $year) ?? throw new \LogicException("The sequence {$key} ({$year}) could not be made.");
    }

    private function locked(string $key, int $year): ?Sequence
    {
        return Sequence::query()->where('key', $key)->where('year', $year)->lockForUpdate()->first();
    }

    private function yearFor(string $key, ?string $date): int
    {
        return $this->sequences->definition($key)['yearly'] ? $this->fiscalYear->of($date ?? Clock::date()) : 0;
    }
}
