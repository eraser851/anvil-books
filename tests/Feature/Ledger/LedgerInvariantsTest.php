<?php

namespace Tests\Feature\Ledger;

use App\Journal\JournalDrafts;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Posting;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\Sequences;
use App\Ledger\Source;
use App\Ledger\YearClose;
use App\Models\LedgerEntry;
use App\Models\LockChange;
use App\Models\User;
use App\Opening\OpeningEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use ReflectionMethod;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\WritesTheLarkspurLedger;
use Tests\TestCase;

/**
 * The framework plan's "Done when" invariants that belong to the posting
 * engine: reversal restores every balance, for each of the fixture's entries
 * in a copy; and no service method changes or deletes a posted entry or line
 * (the models refusing it is proved in InsertOnlyModelsTest; idempotency and
 * gapless numbers in PostingTest, NumberingTest and LarkspurReplayTest).
 */
class LedgerInvariantsTest extends TestCase
{
    use RunsOnEngines;
    use WritesTheLarkspurLedger;

    /** @return array<string, int> code => balance from every line dated on or before $date, leaving out some entries; none at zero */
    private function balances(string $date, array $leaveOut = []): array
    {
        $query = DB::table('ledger_lines')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.account_id')
            ->where('ledger_lines.entry_date', '<=', $date);

        if ($leaveOut !== []) {
            $query->whereNotIn('ledger_lines.entry_id', $leaveOut);
        }

        $balances = [];

        foreach ($query->get(['ledger_accounts.code', 'ledger_lines.amount_minor']) as $line) {
            $balances[$line->code] = ($balances[$line->code] ?? 0) + (int) $line->amount_minor;
        }

        ksort($balances, SORT_STRING);

        return array_filter($balances, static fn (int $balance): bool => $balance !== 0);
    }

    public function test_reversing_any_entry_restores_every_balance_on_every_later_date(): void
    {
        // The fixture's ledger with no lock, so every entry may be reversed on its own date.
        $this->writeTheLarkspurLedger(false);
        $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00:00', 'UTC'));
        $dates = self::larkspurYear()['report_dates']['as_of'];
        $reversed = 0;
        $compared = 0;

        foreach (LedgerEntry::query()->orderBy('id')->get() as $entry) {
            DB::beginTransaction();

            try {
                $reversal = $entry->reversedBy()->first() ?? app(Reversal::class)->reverse($entry, (string) $entry->entry_date, 'A copy, to prove the reversal');
            } catch (Refused $refused) {
                DB::rollBack();
                $this->fail("{$entry->number} could not be reversed: {$refused->getMessage()}");
            }

            foreach ($dates as $date) {
                // From the later of the two dates on (an existing reversal may be dated after its original).
                if ($date < max((string) $entry->entry_date, (string) $reversal->entry_date)) {
                    continue;
                }

                $this->assertSame($this->balances($date, [$entry->id, $reversal->id]), $this->balances($date), "reversing {$entry->number}, balances at {$date}");
                $compared++;
            }

            DB::rollBack();
            $reversed++;
        }

        $this->assertSame(112, $reversed);
        $this->assertGreaterThan(700, $compared);
        $this->assertSame(112, LedgerEntry::query()->count(), 'every copy was rolled back');
    }

    public function test_no_service_method_changes_or_deletes_a_posted_entry_or_line(): void
    {
        $this->writeTheLarkspurLedger();
        $this->actingAs(User::query()->forceCreate(['id' => 1, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'not-a-real-hash']));
        $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00:00', 'UTC'));

        $entries = DB::table('ledger_entries')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        $lines = DB::table('ledger_lines')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        $called = [];
        $call = static function (string $class, string $method, \Closure $do) use (&$called): void {
            $called[$class][] = $method;

            try {
                $do();
            } catch (Refused) {
                // A refusal is an answer too; it writes nothing.
            }
        };
        $cash = DB::table('ledger_accounts')->where('code', '1010')->value('id');
        $rent = DB::table('ledger_accounts')->where('code', '6010')->value('id');
        $cedar = DB::table('contacts')->where('name', 'Cedar Lane Properties')->value('id');
        $drafts = app(JournalDrafts::class);

        $call(Posting::class, 'post', static fn () => app(Posting::class)->post(new EntryInput(new Source('journal_draft', 4, 'posted'), '2027-01-25', 'The same source again', 'journal', [new LineInput($rent, 1), new LineInput($cash, -1)])));
        $call(Posting::class, 'post', static fn () => app(Posting::class)->post(new EntryInput(new Source('test', 1, 'posted'), '2027-01-25', 'A new entry', 'journal', [new LineInput($rent, 100, $cedar), new LineInput($cash, -100)])));
        $call(Posting::class, 'post', static fn () => app(Posting::class)->post(new EntryInput(new Source('test', 2, 'posted'), '2026-06-30', 'Into closed books', 'journal', [new LineInput($rent, 100), new LineInput($cash, -100)])));
        $call(Posting::class, 'hold', static fn () => DB::transaction(static fn () => app(Posting::class)->hold([$cedar, null])));
        $call(Posting::class, 'refusals', static fn () => app(Posting::class)->refusals(new EntryInput(new Source('test', 3, 'posted'), '2027-01-25', 'Asked about, not posted', 'journal', [new LineInput($rent, 100), new LineInput($cash, -100)])));
        $call(Reversal::class, 'reverse', static fn () => app(Reversal::class)->reverse(50, '2027-01-26', 'An entry in closed books, reversed in open books'));
        $call(Reversal::class, 'reverse', static fn () => app(Reversal::class)->reverse(23, '2027-01-26'));
        $call(Reversal::class, 'reverse', static fn () => app(Reversal::class)->reverse(1, '2027-01-26'));
        // A document's own sequence: a number taken from an entry sequence without posting would be a gap.
        app(Sequences::class)->define('test_document', 'TD-', 4, false);
        $call(Numbering::class, 'next', static fn () => app(Numbering::class)->next('test_document'));
        $call(Numbering::class, 'setNext', static fn () => app(Numbering::class)->setNext('test_document', 50));
        $call(Numbering::class, 'peek', static fn () => app(Numbering::class)->peek('journal'));
        $call(Numbering::class, 'holdLedger', static fn () => DB::transaction(static fn () => app(Numbering::class)->holdLedger()));
        $call(Numbering::class, 'holdSequence', static fn () => DB::transaction(static fn () => app(Numbering::class)->holdSequence('test_document')));
        $call(Lock::class, 'closedThrough', static fn () => app(Lock::class)->closedThrough());
        $call(Lock::class, 'isOpen', static fn () => app(Lock::class)->isOpen('2026-12-31'));
        $call(Lock::class, 'firstOpenDate', static fn () => app(Lock::class)->firstOpenDate());
        $call(Lock::class, 'booksStart', static fn () => app(Lock::class)->booksStart());
        $call(Lock::class, 'openYear', static fn () => app(Lock::class)->openYear(app(Lock::class)->closedThrough()));
        $call(Lock::class, 'closingRefusals', static fn () => app(Lock::class)->closingRefusals('2027-01-31', '2026-12-31'));
        $call(Lock::class, 'close', static fn () => app(Lock::class)->close('2027-01-31'));
        $call(Lock::class, 'reopen', static fn () => app(Lock::class)->reopen('2026-12-31', 'To post a late January bill'));
        $call(Lock::class, 'write', static fn () => DB::transaction(static fn () => app(Lock::class)->write(LockChange::CLOSE, '2027-01-31', '2026-12-31', null, null, null, 'lock.closed', null)));
        $call(YearClose::class, 'checklist', static fn () => app(YearClose::class)->checklist(2026));
        $call(YearClose::class, 'close', static fn () => app(YearClose::class)->close(2026));
        $call(JournalDrafts::class, 'preview', static fn () => $drafts->preview(1));
        $call(JournalDrafts::class, 'post', static fn () => $drafts->post(1));
        $call(JournalDrafts::class, 'update', static fn () => $drafts->update(1, 1, '2026-01-02', 'Changed', []));
        $call(JournalDrafts::class, 'discard', static fn () => $drafts->discard(1));
        $call(JournalDrafts::class, 'copyFromEntry', static fn () => $drafts->copyFromEntry(5));
        $call(JournalDrafts::class, 'byFormKey', static fn () => $drafts->byFormKey('00000000-0000-4000-8000-000000000000'));
        $call(JournalDrafts::class, 'create', static fn () => $drafts->post($drafts->create('2027-02-01', 'Rent', [['account_id' => $rent, 'amount_minor' => 85000, 'contact_id' => $cedar], ['account_id' => $cash, 'amount_minor' => -85000]])));
        $call(OpeningEntry::class, 'enter', static fn () => app(OpeningEntry::class)->enter('2026-01-01', []));
        $call(OpeningEntry::class, 'current', static fn () => app(OpeningEntry::class)->current());
        $call(OpeningEntry::class, 'hold', static fn () => DB::transaction(static fn () => app(OpeningEntry::class)->hold(LedgerEntry::query()->findOrFail(1), [new LineInput($rent, 1, $cedar)])));
        $call(OpeningEntry::class, 'correct', static fn () => app(OpeningEntry::class)->correct('2026-01-01', []));

        // Every public method of every service was called.
        foreach ($called as $class => $methods) {
            $public = array_map(static fn (ReflectionMethod $method): string => $method->getName(), array_filter(
                (new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC),
                static fn (ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === $class && ! $method->isConstructor() && ! $method->isStatic(),
            ));
            sort($public);
            $methods = array_values(array_unique($methods));
            sort($methods);
            $this->assertSame($public, $methods, "every public method of {$class} is called here");
        }

        // What was posted before is exactly as it was; the services only added.
        $this->assertSame($entries, array_slice(DB::table('ledger_entries')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(), 0, count($entries)));
        $this->assertSame($lines, array_slice(DB::table('ledger_lines')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(), 0, count($lines)));
        $this->assertGreaterThan(112, DB::table('ledger_entries')->count(), 'some calls posted new entries');

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }
}
