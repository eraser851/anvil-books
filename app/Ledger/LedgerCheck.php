<?php

namespace App\Ledger;

use Anvil\Core\Money;
use App\Banking\BankCheck;
use Illuminate\Support\Facades\DB;

/**
 * Checks the ledger as it is stored (the framework plan's section I), reading
 * the rows themselves, never through the models, so a row changed outside the
 * app (a database tool, a bad restore) is found and named:
 *
 *  - every entry has at least two lines, none of zero, and sums to zero
 *    (entry_unbalanced);
 *  - the whole ledger sums to zero (ledger_unbalanced);
 *  - every line carries its entry's date (line_date);
 *  - each sequence's numbers run 1, 2, 3 ... with no gap, no repeat and none
 *    past the sequence's next number, and every entry's number belongs to a
 *    sequence that numbers entries (number_gap);
 *  - the fingerprint chain verifies, entry by entry (chain_broken);
 *  - no entry dated on or before the lock date was posted while that lock was
 *    in force, by the history of lock changes (posted_into_closed_books);
 *  - every reversal mirrors its original, line for line, and is not dated
 *    before it (reversal_mismatch);
 *  - every posted journal draft with a date to reverse on has its entry
 *    reversed on that date, since the two were posted together
 *    (reversal_missing);
 *  - every bank start that stands holds to the cent, every import of the
 *    bank's lines agrees with its lines, every match that stands has two equal
 *    sides, every deposit agrees with its entry, and every finished statement
 *    still adds up, by their own check (App\Banking\BankCheck, whose faults
 *    are among these).
 *
 * It only reads. It is evidence, not a lock.
 */
final class LedgerCheck
{
    public const ENTRY_UNBALANCED = 'entry_unbalanced';

    public const LEDGER_UNBALANCED = 'ledger_unbalanced';

    public const LINE_DATE = 'line_date';

    public const NUMBER_GAP = 'number_gap';

    public const CHAIN_BROKEN = 'chain_broken';

    public const POSTED_INTO_CLOSED_BOOKS = 'posted_into_closed_books';

    public const REVERSAL_MISMATCH = 'reversal_mismatch';

    public const REVERSAL_MISSING = 'reversal_missing';

    public function __construct(private readonly Sequences $sequences, private readonly BankCheck $bank) {}

    /** @return list<LedgerFault> none when the ledger is whole */
    public function run(): array
    {
        $faults = [];
        $entries = DB::table('ledger_entries')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->keyBy('id')->all();
        $lines = [];

        foreach (DB::table('ledger_lines')->orderBy('entry_id')->orderBy('line_no')->get() as $line) {
            $lines[(int) $line->entry_id][] = (array) $line;
        }

        array_push($faults, ...$this->balances($entries, $lines));
        array_push($faults, ...$this->numbers($entries));
        array_push($faults, ...$this->chain($entries, $lines));
        array_push($faults, ...$this->lockHistory($entries));
        array_push($faults, ...$this->reversals($entries, $lines));
        array_push($faults, ...$this->reversedOn($entries));
        array_push($faults, ...$this->bank->run());

        return $faults;
    }

    /** How many entries and lines there are, for the command's last line. @return array{entries: int, lines: int} */
    public function counts(): array
    {
        return ['entries' => DB::table('ledger_entries')->count(), 'lines' => DB::table('ledger_lines')->count()];
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @param  array<int, list<array<string, mixed>>>  $lines
     * @return list<LedgerFault>
     */
    private function balances(array $entries, array $lines): array
    {
        $faults = [];
        $ledger = Money::zero();

        foreach ($entries as $id => $entry) {
            $own = $lines[$id] ?? [];
            $sum = Money::sum(array_map(static fn (array $line): Money => Money::ofMinor((string) $line['amount_minor']), $own));
            $ledger = $ledger->plus($sum);

            if (count($own) < 2) {
                $faults[] = new LedgerFault(self::ENTRY_UNBALANCED, sprintf('%s has %d %s; an entry has at least two.', $entry['number'], count($own), count($own) === 1 ? 'line' : 'lines'));
            }

            if (! $sum->isZero()) {
                $faults[] = new LedgerFault(self::ENTRY_UNBALANCED, sprintf('%s does not add up to zero: it is out by %s.', $entry['number'], $sum->formatSigned()));
            }

            foreach ($own as $line) {
                if (Money::ofMinor((string) $line['amount_minor'])->isZero()) {
                    $faults[] = new LedgerFault(self::ENTRY_UNBALANCED, sprintf('%s line %s is $0.00.', $entry['number'], $line['line_no']));
                }

                if (Dates::plain((string) $line['entry_date']) !== Dates::plain((string) $entry['entry_date'])) {
                    $faults[] = new LedgerFault(self::LINE_DATE, sprintf('%s line %s is dated %s, but its entry is dated %s.', $entry['number'], $line['line_no'], Dates::plain((string) $line['entry_date']), Dates::plain((string) $entry['entry_date'])));
                }
            }
        }

        // Lines whose entry is missing count in the database's own sum too.
        $stored = Money::ofMinor((string) DB::table('ledger_lines')->sum('amount_minor'));

        foreach ([$ledger, $stored] as $total) {
            if (! $total->isZero()) {
                $faults[] = new LedgerFault(self::LEDGER_UNBALANCED, sprintf('The whole ledger does not add up to zero: it is out by %s.', $total->formatSigned()));

                break;
            }
        }

        return $faults;
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return list<LedgerFault>
     */
    private function numbers(array $entries): array
    {
        $faults = [];
        $used = $this->sequences->forEntries();
        $patterns = [];
        $taken = [];

        foreach (DB::table('sequences')->whereIn('key', $used)->orderBy('key')->orderBy('year')->get() as $sequence) {
            $label = $sequence->key.((int) $sequence->year > 0 ? " ({$sequence->year})" : '');
            $prefix = $sequence->prefix.((bool) $sequence->yearly && (int) $sequence->year > 0 ? $sequence->year.'-' : '');
            $patterns[$label] = ['pattern' => '/^'.preg_quote((string) $prefix, '/').'(\d+)$/', 'next' => (int) $sequence->next_number];
            $taken[$label] = [];
        }

        foreach ($entries as $entry) {
            $found = false;

            foreach ($patterns as $label => $sequence) {
                if (preg_match($sequence['pattern'], (string) $entry['number'], $match) === 1) {
                    $taken[$label][] = (int) $match[1];
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                $faults[] = new LedgerFault(self::NUMBER_GAP, sprintf('Entry %s is numbered %s, which belongs to no sequence that numbers entries.', $entry['id'], $entry['number']));
            }
        }

        foreach ($taken as $label => $numbers) {
            $last = $patterns[$label]['next'] - 1;
            $counts = array_count_values($numbers);

            foreach ($counts as $number => $count) {
                if ($count > 1) {
                    $faults[] = new LedgerFault(self::NUMBER_GAP, sprintf('The %s sequence gives number %d to %d entries.', $label, $number, $count));
                }

                if ($number > $last || $number < 1) {
                    $faults[] = new LedgerFault(self::NUMBER_GAP, sprintf('The %s sequence has given numbers up to %d, but an entry carries %d.', $label, $last, $number));
                }
            }

            for ($number = 1; $number <= $last; $number++) {
                if (! isset($counts[$number])) {
                    $faults[] = new LedgerFault(self::NUMBER_GAP, sprintf('The %s sequence has a gap: number %d was given and no entry carries it.', $label, $number));
                }
            }
        }

        return $faults;
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @param  array<int, list<array<string, mixed>>>  $lines
     * @return list<LedgerFault>
     */
    private function chain(array $entries, array $lines): array
    {
        $faults = [];
        $previous = Fingerprint::GENESIS;

        foreach ($entries as $id => $entry) {
            $stored = (string) $entry['fingerprint'];

            if (! hash_equals(Fingerprint::of($entry, $lines[$id] ?? [], $previous), $stored)) {
                $faults[] = new LedgerFault(self::CHAIN_BROKEN, sprintf('%s does not match its fingerprint: the entry, its lines or the entry before it changed after it was posted.', $entry['number']));
            }

            $previous = $stored;
        }

        return $faults;
    }

    /**
     * Each entry against the lock in force when it was posted: the newest lock
     * change before its posting time. When lock changes share the posting's
     * second, which came first cannot be told, so the entry is judged against
     * the lowest of those locks and is named only if every one of them would
     * have refused it.
     *
     * @param  array<int, array<string, mixed>>  $entries
     * @return list<LedgerFault>
     */
    private function lockHistory(array $entries): array
    {
        $changes = DB::table('lock_changes')->orderBy('id')->get(['changed_at', 'closed_through'])
            ->map(static fn (object $row): array => ['at' => (string) $row->changed_at, 'through' => $row->closed_through === null ? null : Dates::plain((string) $row->closed_through)])
            ->all();

        if ($changes === []) {
            return [];
        }

        $faults = [];

        foreach ($entries as $entry) {
            $postedAt = (string) $entry['posted_at'];
            $before = null;
            $candidates = [];

            foreach ($changes as $change) {
                if ($change['at'] < $postedAt) {
                    $before = $change;
                } elseif ($change['at'] === $postedAt) {
                    $candidates[] = $change;
                }
            }

            if ($before !== null) {
                $candidates[] = $before;
            } elseif ($candidates !== []) {
                // Before the first lock change nothing was closed, and the posting may have come first.
                continue;
            }

            if ($candidates === [] || in_array(null, array_column($candidates, 'through'), true)) {
                continue;
            }

            $lowest = min(array_column($candidates, 'through'));
            $date = Dates::plain((string) $entry['entry_date']);

            if ($date <= $lowest) {
                $faults[] = new LedgerFault(self::POSTED_INTO_CLOSED_BOOKS, sprintf('%s is dated %s but was posted at %s UTC, while the books were closed through %s.', $entry['number'], $date, $postedAt, $lowest));
            }
        }

        return $faults;
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @param  array<int, list<array<string, mixed>>>  $lines
     * @return list<LedgerFault>
     */
    private function reversals(array $entries, array $lines): array
    {
        $faults = [];

        foreach ($entries as $id => $entry) {
            if ($entry['reverses_entry_id'] === null) {
                continue;
            }

            $original = $entries[(int) $entry['reverses_entry_id']] ?? null;

            if ($original === null) {
                $faults[] = new LedgerFault(self::REVERSAL_MISMATCH, sprintf('%s reverses entry %s, which is not in the ledger.', $entry['number'], $entry['reverses_entry_id']));

                continue;
            }

            if (Dates::plain((string) $entry['entry_date']) < Dates::plain((string) $original['entry_date'])) {
                $faults[] = new LedgerFault(self::REVERSAL_MISMATCH, sprintf('%s is dated before %s, the entry it reverses.', $entry['number'], $original['number']));
            }

            $mirror = $lines[$id] ?? [];
            $source = $lines[(int) $original['id']] ?? [];

            if (count($mirror) !== count($source)) {
                $faults[] = new LedgerFault(self::REVERSAL_MISMATCH, sprintf('%s has %d lines; %s, which it reverses, has %d.', $entry['number'], count($mirror), $original['number'], count($source)));

                continue;
            }

            foreach ($source as $index => $line) {
                $turned = $mirror[$index];
                $same = (string) $turned['account_id'] === (string) $line['account_id']
                    && Money::ofMinor((string) $turned['amount_minor'])->equals(Money::ofMinor((string) $line['amount_minor'])->negated())
                    && (string) ($turned['contact_id'] ?? '') === (string) ($line['contact_id'] ?? '');

                if (! $same) {
                    $faults[] = new LedgerFault(self::REVERSAL_MISMATCH, sprintf('%s line %s does not turn around %s line %s (the same account and contact, the amount on the other side).', $entry['number'], $turned['line_no'], $original['number'], $line['line_no']));
                }
            }
        }

        return $faults;
    }

    /**
     * A posted draft never changes, and neither does an entry; so what "Reverse
     * on" asked for was posted with it and is still there. A date still to come
     * is no fault.
     *
     * @param  array<int, array<string, mixed>>  $entries
     * @return list<LedgerFault>
     */
    private function reversedOn(array $entries): array
    {
        $faults = [];
        $reversals = [];

        foreach ($entries as $entry) {
            if ($entry['reverses_entry_id'] !== null) {
                $reversals[(int) $entry['reverses_entry_id']] = $entry;
            }
        }

        foreach (DB::table('journal_drafts')->whereNotNull('posted_entry_id')->whereNotNull('reverse_on')->orderBy('id')->get(['posted_entry_id', 'reverse_on']) as $draft) {
            $id = (int) $draft->posted_entry_id;
            $on = Dates::plain((string) $draft->reverse_on);
            $number = $entries[$id]['number'] ?? "entry {$id}";
            $reversal = $reversals[$id] ?? null;

            if ($reversal === null) {
                $faults[] = new LedgerFault(self::REVERSAL_MISSING, sprintf('%s was posted to be reversed on %s, but no entry reverses it.', $number, $on));
            } elseif (Dates::plain((string) $reversal['entry_date']) !== $on) {
                $faults[] = new LedgerFault(self::REVERSAL_MISSING, sprintf('%s was posted to be reversed on %s, but %s, which reverses it, is dated %s.', $number, $on, $reversal['number'], Dates::plain((string) $reversal['entry_date'])));
            }
        }

        return $faults;
    }
}
