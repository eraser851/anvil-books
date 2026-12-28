<?php

namespace Tests\Feature\Ledger;

use App\Journal\JournalDrafts;
use App\Ledger\LineInput;
use App\Ledger\Reversal;
use App\Models\LedgerEntry;
use App\Opening\OpeningBalances;
use App\Opening\OpeningEntry;
use Closure;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * The lock order of what posts with no document: a journal entry, a reversal,
 * a reversal with a copy, the opening entry and its correction. The contacts
 * the lines name come before the ledger, since the lines' foreign keys ask
 * for them and a payment or an expense of the same contact holds its row
 * while it waits for the ledger (Posting::hold()). Read from the queries each
 * sends, so it holds on every engine; that two writes at once do not stop
 * each other is LedgerTwoProcessTest's.
 */
class PostingLockOrderTest extends TestCase
{
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $this->stepOn('2026-01-15');
        $this->showLocksInQueries();
    }

    private function draft(): int
    {
        // Named out of id order, one of them twice, and one line with none.
        return app(JournalDrafts::class)->create('2026-01-15', 'Shared costs', [
            ['account_id' => $this->accountIds['6010'], 'amount_minor' => 5000, 'contact_id' => $this->contactIds['cedar']],
            ['account_id' => $this->accountIds['6050'], 'amount_minor' => 3000, 'contact_id' => $this->contactIds['keyline']],
            ['account_id' => $this->accountIds['6050'], 'amount_minor' => 1000, 'contact_id' => $this->contactIds['cedar']],
            ['account_id' => $this->accountIds['1010'], 'amount_minor' => -9000],
        ])->id;
    }

    public function test_a_journal_entry_and_its_reversal_hold_their_contacts_before_the_ledger(): void
    {
        $contacts = [$this->contactIds['keyline'], $this->contactIds['cedar']];
        $first = $this->draft();
        $second = $this->draft();

        $this->assertTheContactsAreHeldBeforeTheLedger('a journal entry', $contacts, fn () => app(JournalDrafts::class)->post($first));
        app(JournalDrafts::class)->post($second);
        [$one, $two] = LedgerEntry::query()->orderBy('id')->get()->all();
        $this->assertTheContactsAreHeldBeforeTheLedger('a reversal', $contacts, fn () => app(Reversal::class)->reverse($one, '2026-01-15'));
        $this->assertTheContactsAreHeldBeforeTheLedger('a reversal with a copy', $contacts, fn () => $this->post(route('journal.reverse.store', $two), ['date' => '2026-01-15', 'memo' => '', 'copy' => '1'])->assertRedirect());
        $this->assertSame(4, LedgerEntry::query()->count());
    }

    public function test_a_draft_with_a_date_to_reverse_on_asks_for_what_a_post_and_a_reversal_do_and_in_that_order(): void
    {
        $drafts = app(JournalDrafts::class);
        $plain = $this->draft();
        $pair = $this->draft();
        $lines = $drafts->preview($pair)['entry']['lines'];
        $drafts->update($pair, 1, '2026-01-15', 'Shared costs', array_map(static fn (LineInput $line): array => ['account_id' => $line->account, 'amount_minor' => $line->amountMinor, 'contact_id' => $line->contactId], $lines), '2026-02-01');

        // Each row the first time it is asked for: what is asked for again is held already.
        $order = function (Closure $write): array {
            $first = [];

            foreach ($this->locksOf($write) as [$table, $value]) {
                $first[] = in_array($table, ['contacts', 'sequences'], true) ? "{$table} {$value}" : $table;
            }

            return array_values(array_unique($first));
        };
        $post = $order(static fn () => $drafts->post($plain));
        $this->assertSame(['journal_drafts', 'contacts '.$this->contactIds['keyline'], 'contacts '.$this->contactIds['cedar'], 'sequences journal'], array_slice($post, 0, 4));
        $reversal = $order(static fn () => app(Reversal::class)->reverse(LedgerEntry::query()->where('source_id', $plain)->sole(), '2026-02-01'));
        $asked = $order(static fn () => $drafts->post($pair));
        $this->assertSame(array_slice($post, 0, 4), array_slice($asked, 0, 4));
        $this->assertEqualsCanonicalizing(array_values(array_unique([...$post, ...$reversal])), $asked, 'nothing else is asked for');

        // And the lock date is read only once the ledger is held.
        $another = $drafts->create('2026-01-15', 'Shared costs', array_map(static fn (LineInput $line): array => ['account_id' => $line->account, 'amount_minor' => $line->amountMinor, 'contact_id' => $line->contactId], $lines), null, '2026-02-01');
        $this->assertTheContactsAreHeldBeforeTheLedger('an entry and its reversal', [$this->contactIds['keyline'], $this->contactIds['cedar']], fn () => $drafts->post($another));
    }

    public function test_the_opening_entry_and_its_correction_hold_the_old_and_the_new_contacts_before_the_ledger(): void
    {
        $lines = fn (string $customer): array => [
            new LineInput($this->accountIds['1200'], 5000, $this->contactIds[$customer]),
            new LineInput($this->accountIds['3900'], -5000),
        ];
        [$westbrook, $hollis, $okafor] = [$this->contactIds['westbrook'], $this->contactIds['hollis'], $this->contactIds['okafor']];
        $books = app(OpeningBalances::class);

        $this->assertTheContactsAreHeldBeforeTheLedger('the opening entry', [$okafor], fn () => $books->enter('2026-01-01', $lines('okafor')));
        $this->assertCorrectionHolds([$westbrook, $okafor], fn () => $books->correct('2026-01-01', $lines('westbrook')));
        $this->assertCorrectionHolds([$westbrook, $hollis], fn () => app(OpeningEntry::class)->correct('2026-01-01', $lines('hollis')));
        $this->assertSame(5, LedgerEntry::query()->count());
    }

    /** @param list<int> $contacts */
    private function assertCorrectionHolds(array $contacts, Closure $write): void
    {
        $this->assertTheContactsAreHeldBeforeTheLedger('a correction', $contacts, $write);
    }
}
