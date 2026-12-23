<?php

namespace Tests\Feature\Ledger;

use App\History\Action;
use App\Journal\JournalDrafts;
use App\Ledger\FiscalYear;
use App\Ledger\Gates;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Models\HistoryEntry;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Opening\OpeningEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * Journal drafts and their posting, copying a posted entry to a new draft,
 * the opening entry and its correction rule (section G), the books' gates
 * (F23) and when the fiscal year's first month may still change. Each
 * service's change writes exactly one history line (posting a draft two, in
 * one batch: the entry's and the draft's).
 */
class JournalDraftsAndOpeningTest extends TestCase
{
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $this->stepOn('2026-01-01');
    }

    /** @return list<LineInput> */
    private function openingLines(): array
    {
        return $this->larkspurLines(self::larkspurYear()['entries'][0]['lines']);
    }

    private function rentLines(int $amount = 85000): array
    {
        return [
            ['account_id' => $this->accountIds['6010'], 'amount_minor' => $amount, 'contact_id' => $this->contactIds['cedar']],
            ['account_id' => $this->accountIds['1010'], 'amount_minor' => -$amount],
        ];
    }

    /** Runs $change and returns the history lines it wrote. */
    private function historyOf(\Closure $change): array
    {
        $last = (int) DB::table('activity_history')->max('id');
        $change();

        return HistoryEntry::query()->where('id', '>', $last)->orderBy('id')->get()->all();
    }

    public function test_a_draft_is_made_changed_posted_and_then_read_only_with_one_history_line_per_change(): void
    {
        $drafts = app(JournalDrafts::class);

        $made = $this->historyOf(function () use ($drafts, &$draft): void {
            $draft = $drafts->create('2026-01-02', 'Rent', [['account_id' => $this->accountIds['6010']]]);
        });
        $this->assertSame([Action::DRAFT_CREATED], array_map(static fn (HistoryEntry $line): string => $line->action, $made));

        $changed = $this->historyOf(function () use ($drafts, $draft): void {
            $drafts->update($draft, 1, '2026-01-02', 'Workshop rent, January', $this->rentLines());
        });
        $this->assertSame([Action::DRAFT_CHANGED], array_map(static fn (HistoryEntry $line): string => $line->action, $changed));
        $this->assertSame('Rent', $changed[0]->old_values['memo']);
        $this->assertCount(2, $changed[0]->new_values['lines']);

        // Another tab, still on version 1.
        try {
            $drafts->update($draft, 1, '2026-01-03', 'Old tab', []);
            $this->fail('A change from an old version must be refused.');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::DRAFT_CHANGED_ELSEWHERE], $refused->reasons());
        }

        $posted = $this->historyOf(function () use ($drafts, $draft, &$entry): void {
            $entry = $drafts->post($draft);
        });
        $this->assertSame([Action::ENTRY_POSTED, Action::DRAFT_POSTED], array_map(static fn (HistoryEntry $line): string => $line->action, $posted));
        $this->assertNotNull($posted[0]->batch);
        $this->assertSame($posted[0]->batch, $posted[1]->batch);

        $this->assertSame(['J-0001', 'journal_draft', $draft->id, 'posted', 'journal'], [$entry->number, $entry->source_type, $entry->source_id, $entry->source_event, $entry->kind]);
        $this->assertSame($entry->id, JournalDraft::query()->findOrFail($draft->id)->posted_entry_id);

        // Posting again returns the entry and writes nothing; changing or discarding is refused.
        $this->assertSame([], $this->historyOf(fn () => $this->assertSame($entry->id, $drafts->post($draft)->id)));

        foreach ([fn () => $drafts->update($draft, 2, '2026-01-02', 'Too late', []), fn () => $drafts->discard($draft)] as $attempt) {
            try {
                $attempt();
                $this->fail('A posted draft is read-only.');
            } catch (Refused $refused) {
                $this->assertSame([Reasons::DRAFT_POSTED], $refused->reasons());
            }
        }
    }

    public function test_an_incomplete_draft_is_refused_and_stays_a_draft_and_a_discarded_one_is_gone(): void
    {
        $drafts = app(JournalDrafts::class);
        $draft = $drafts->create(null, null, [['account_id' => $this->accountIds['6010'], 'amount_minor' => 100], ['amount_minor' => -100], ['account_id' => $this->accountIds['1010']]]);

        try {
            $drafts->post($draft);
            $this->fail('Refused');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::DATE_REQUIRED, Reasons::UNKNOWN_ACCOUNT, Reasons::ZERO_AMOUNT], $refused->reasons());
            $this->assertSame('The entry needs a date. Line 2 names no account. Line 3 has no amount.', $refused->getMessage());
        }

        $this->assertNull(JournalDraft::query()->findOrFail($draft->id)->posted_entry_id);
        $this->assertSame(0, DB::table('ledger_entries')->count());

        $discarded = $this->historyOf(fn () => $drafts->discard($draft));
        $this->assertSame([Action::DRAFT_DISCARDED], array_map(static fn (HistoryEntry $line): string => $line->action, $discarded));
        $this->assertSame(0, DB::table('journal_drafts')->count());
        $this->assertSame(0, DB::table('journal_draft_lines')->count());
    }

    public function test_a_posted_entry_is_copied_to_a_new_draft_with_its_lines_and_no_date(): void
    {
        $drafts = app(JournalDrafts::class);
        $this->stepOn('2026-01-02');
        $entry = $drafts->post($drafts->create('2026-01-02', 'Workshop rent', $this->rentLines()));

        // Reverse and copy to a new draft: the correction in two steps.
        app(Reversal::class)->reverse($entry, '2026-01-05', 'Posted to the wrong account');
        $copied = $this->historyOf(function () use ($drafts, $entry, &$copy): void {
            $copy = $drafts->copyFromEntry($entry);
        });

        $this->assertSame([Action::DRAFT_CREATED], array_map(static fn (HistoryEntry $line): string => $line->action, $copied));
        $this->assertSame('J-0001', $copied[0]->new_values['copied_from']);
        $this->assertSame([null, 'Workshop rent', $entry->id, null], [$copy->entry_date, $copy->memo, $copy->copied_from_entry_id, $copy->posted_entry_id]);
        $this->assertSame($entry->id, $copy->copiedFrom->id);
        $this->assertSame(
            $this->rentLines(),
            $copy->lines()->get()->map(static fn ($line): array => array_filter(['account_id' => $line->account_id, 'amount_minor' => $line->amount_minor, 'contact_id' => $line->contact_id], static fn ($value): bool => $value !== null))->all(),
        );

        $drafts->update($copy, 1, '2026-01-05', 'Workshop rent', $this->rentLines(80000));
        $this->assertSame('J-0003', $drafts->post($copy)->number);
    }

    public function test_the_opening_entry_posts_from_its_own_sequence_and_the_contact_rule_holds_on_it_too(): void
    {
        $opening = app(OpeningEntry::class);

        // The owner's decision: no exemption for the opening entry.
        $lines = $this->openingLines();
        $lines[2] = new LineInput($lines[2]->account, $lines[2]->amountMinor);

        try {
            $opening->enter('2026-01-01', $lines);
            $this->fail('A receivables line with no customer is refused in the opening entry too.');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::CONTACT_REQUIRED], $refused->reasons());
        }

        $entry = $opening->enter('2026-01-01', $this->openingLines(), 'Opening balances moved in from the spreadsheet');
        $this->assertSame(['OB-0001', 'opening', 'opening', 0, 'posted'], [$entry->number, $entry->kind, $entry->source_type, $entry->source_id, $entry->source_event]);
        $this->assertSame($entry->id, $opening->enter('2026-01-01', $this->openingLines())->id, 'entering again returns the one that stands');
        $this->assertSame('2026-01-01', app(Lock::class)->booksStart());
    }

    public function test_the_opening_entry_is_corrected_while_its_date_is_open_and_not_after(): void
    {
        $opening = app(OpeningEntry::class);
        $first = $opening->enter('2026-01-01', $this->openingLines());

        // Moved in a day later than first entered: reverse and enter again.
        $this->stepOn('2026-01-03');
        $corrected = $opening->correct('2026-01-02', $this->openingLines());

        $this->assertSame(['OB-0002', 'opening', $first->id, '2026-01-02'], [$corrected->number, $corrected->source_type, $corrected->source_id, $corrected->entry_date]);
        $this->assertSame('J-0001', $first->reversedBy()->value('number'));
        $this->assertSame($corrected->id, $opening->current()->id);
        $this->assertSame('2026-01-02', app(Lock::class)->booksStart());

        // Once its date is closed, the opening entry is corrected with ordinary entries only.
        $this->stepOn('2026-02-03');
        app(Lock::class)->close('2026-01-31');

        try {
            $opening->correct('2026-01-02', $this->openingLines(), 'Again', '2026-02-03');
            $this->fail('Refused');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::OPENING_ENTRY_LOCKED], $refused->reasons());
        }

        $this->assertSame(3, LedgerEntry::query()->count());
        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }

    public function test_the_fiscal_year_start_may_change_only_until_the_first_entry_posts(): void
    {
        $this->assertTrue(FiscalYear::startMayChange());

        app(OpeningEntry::class)->enter('2026-01-01', $this->openingLines());

        $this->assertFalse(FiscalYear::startMayChange());
    }

    public function test_the_fiscal_year_works_out_from_its_first_month(): void
    {
        $calendar = new FiscalYear(1);
        $this->assertSame([2026, '2026-01-01', '2026-12-31'], [$calendar->of('2026-07-15'), $calendar->start(2026), $calendar->end(2026)]);
        $this->assertTrue($calendar->isYearEnd('2026-12-31'));

        // A year starting in July is named by the year it ends in.
        $july = new FiscalYear(7);
        $this->assertSame([2027, 2026], [$july->of('2026-07-01'), $july->of('2026-06-30')]);
        $this->assertSame(['2026-07-01', '2027-06-30'], [$july->start(2027), $july->end(2027)]);
        $this->assertTrue($july->isYearEnd('2027-06-30'));
    }

    public function test_the_books_gates_exist_and_allow_the_owner_only(): void
    {
        $owner = User::query()->findOrFail(1);
        DB::table('users')->insert(['id' => 2, 'name' => 'Second', 'email' => 'second@example.test', 'password' => 'not-a-real-hash', 'created_at' => '2026-01-01 12:00:00', 'updated_at' => '2026-01-01 12:00:00']);
        $second = User::query()->findOrFail(2);

        $this->assertSame(['view-books', 'post-entries', 'manage-chart', 'close-books', 'manage-contacts', 'manage-sales', 'record-expenses', 'reconcile-bank'], array_keys(Gates::GATES));

        foreach (array_keys(Gates::GATES) as $gate) {
            $this->assertTrue(Gate::has($gate), $gate);
            $this->assertTrue(Gate::forUser($owner)->allows($gate), "the owner may {$gate}");
            $this->assertFalse(Gate::forUser($second)->allows($gate), "a second account may not {$gate}");
        }
    }
}
