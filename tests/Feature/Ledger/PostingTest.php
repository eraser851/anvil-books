<?php

namespace Tests\Feature\Ledger;

use App\History\Action;
use App\Ledger\EntryInput;
use App\Ledger\Fingerprint;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Numbering;
use App\Ledger\Posting;
use App\Ledger\PostingCheck;
use App\Ledger\PostingChecks;
use App\Ledger\PostingContext;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Sequences;
use App\Ledger\Source;
use App\Models\HistoryEntry;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * The posting interface (App\Ledger\Posting): what it writes, in one
 * transaction that joins the caller's; that it is idempotent by source, also
 * when the unique key is what catches a second post; each refusal writes
 * nothing; the seams later versions use (a posting rule of their own, a kind
 * numbered from its own sequence). The fixture's refusals are proved in
 * LarkspurReplayTest.
 */
class PostingTest extends TestCase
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

    private function rent(int $draftId = 1, string $date = '2026-01-02', int $amount = 85000, string $kind = 'journal'): EntryInput
    {
        return new EntryInput(new Source('journal_draft', $draftId, 'posted'), $date, 'Workshop rent', $kind, [
            new LineInput($this->accountIds['6010'], $amount, $this->contactIds['cedar']),
            new LineInput($this->accountIds['1010'], -$amount),
        ]);
    }

    /** @return array<string, int> */
    private function rows(): array
    {
        return [
            'entries' => DB::table('ledger_entries')->count(),
            'lines' => DB::table('ledger_lines')->count(),
            'history' => DB::table('activity_history')->count(),
            'journal next' => (int) DB::table('sequences')->where('key', 'journal')->value('next_number'),
        ];
    }

    public function test_an_entry_posts_with_its_number_lines_fingerprint_and_one_history_line(): void
    {
        $entry = app(Posting::class)->post($this->rent());

        $this->assertSame('J-0001', $entry->number);
        $this->assertSame(['2026-01-02', 'journal', 'journal_draft', 1, 'posted', 'Workshop rent', 1], [$entry->entry_date, $entry->kind, $entry->source_type, $entry->source_id, $entry->source_event, $entry->memo, $entry->posted_by]);
        $this->assertSame('2026-01-01 12:00:00', $entry->posted_at->format('Y-m-d H:i:s'));

        $lines = LedgerLine::query()->where('entry_id', $entry->id)->orderBy('line_no')->get();
        $this->assertSame([[1, 85000, '2026-01-02'], [2, -85000, '2026-01-02']], $lines->map(static fn (LedgerLine $line): array => [$line->line_no, $line->amount_minor, $line->entry_date])->all());
        $this->assertSame($this->contactIds['cedar'], $lines[0]->contact_id);
        $this->assertNull($lines[1]->contact_id);

        // The fingerprint is the chain's first link, worked out from the stored rows.
        $row = (array) DB::table('ledger_entries')->where('id', $entry->id)->first();
        $lineRows = DB::table('ledger_lines')->where('entry_id', $entry->id)->get()->map(static fn (object $line): array => (array) $line)->all();
        $this->assertSame(Fingerprint::of($row, $lineRows, Fingerprint::GENESIS), $entry->fingerprint);

        $history = HistoryEntry::query()->where('subject_type', Action::SUBJECT_ENTRY)->sole();
        $this->assertSame([Action::ENTRY_POSTED, Action::SUBJECT_ENTRY, $entry->id, 1], [$history->action, $history->subject_type, $history->subject_id, $history->user_id]);
        $this->assertSame('J-0001', $history->new_values['number']);
        $this->assertSame(85000, $history->new_values['debits_minor']);

        // The next entry chains to this one.
        $next = app(Posting::class)->post($this->rent(2, '2026-02-02'));
        $this->assertSame('J-0002', $next->number);
        $nextRow = (array) DB::table('ledger_entries')->where('id', $next->id)->first();
        $nextLines = DB::table('ledger_lines')->where('entry_id', $next->id)->get()->map(static fn (object $line): array => (array) $line)->all();
        $this->assertSame(Fingerprint::of($nextRow, $nextLines, $entry->fingerprint), $next->fingerprint);
    }

    public function test_the_same_source_event_posts_once_and_takes_no_second_number(): void
    {
        $first = app(Posting::class)->post($this->rent());
        $before = $this->rows();

        // Even with other lines and another date, the source event is what counts.
        $again = app(Posting::class)->post($this->rent(1, '2026-01-09', 12345));

        $this->assertSame($first->id, $again->id);
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame($before, $this->rows());
    }

    public function test_a_second_post_that_gets_past_the_check_is_caught_by_the_unique_key_and_returns_the_first(): void
    {
        $first = app(Posting::class)->post($this->rent());
        $before = $this->rows();

        // A posting whose look-up misses the first entry once, as a second writer racing it would.
        $racing = new class(app(Numbering::class), app(Sequences::class), app(PostingChecks::class), app(Lock::class)) extends Posting
        {
            public int $looks = 0;

            protected function existing(Source $source): ?LedgerEntry
            {
                return $this->looks++ === 0 ? null : parent::existing($source);
            }
        };

        $again = $racing->post($this->rent());

        $this->assertSame(2, $racing->looks, 'it looked again after the unique key refused');
        $this->assertSame($first->id, $again->id);
        $this->assertSame($before, $this->rows(), 'nothing written, no number taken');
    }

    public function test_the_unique_number_is_a_backstop_and_a_refused_insert_leaves_nothing(): void
    {
        app(Posting::class)->post($this->rent());

        // A row written behind the sequence's back takes J-0002 (tests only; the app never does this).
        DB::table('ledger_entries')->insert(['number' => 'J-0002', 'entry_date' => '2026-01-03', 'kind' => 'journal', 'source_type' => 'elsewhere', 'source_id' => 0, 'source_event' => 'posted', 'memo' => 'Written behind the engine', 'reverses_entry_id' => null, 'posted_at' => '2026-01-03 12:00:00', 'posted_by' => null, 'fingerprint' => str_repeat('a', 64)]);
        $before = $this->rows();

        try {
            app(Posting::class)->post($this->rent(2, '2026-02-02'));
            $this->fail('A number used twice must be refused by the unique key.');
        } catch (QueryException) {
            // The unique key on the number refused it.
        }

        $this->assertSame($before, $this->rows(), 'the savepoint took the number back with the rest');
    }

    public function test_it_joins_the_callers_transaction_and_never_commits_on_its_own(): void
    {
        $history = DB::table('activity_history')->count();
        DB::beginTransaction();
        $entry = app(Posting::class)->post($this->rent());
        $this->assertSame(1, DB::transactionLevel(), 'still in the caller\'s transaction');
        $this->assertSame('J-0001', $entry->number);
        DB::rollBack();

        $this->assertSame(0, DB::table('ledger_entries')->count());
        $this->assertSame($history, DB::table('activity_history')->count(), 'only the chart and contacts lines');

        // The number went back with the rollback: no gap.
        $this->assertSame('J-0001', app(Posting::class)->post($this->rent())->number);
    }

    public function test_a_refusal_inside_the_callers_transaction_leaves_the_callers_work_alone(): void
    {
        DB::beginTransaction();
        $kept = app(Posting::class)->post($this->rent());

        try {
            app(Posting::class)->post($this->rent(2, '2026-02-02', 0));
            $this->fail('A line of zero must be refused.');
        } catch (Refused $refused) {
            $this->assertContains(Reasons::ZERO_AMOUNT, $refused->reasons());
        }

        $this->assertSame(1, DB::transactionLevel());
        DB::commit();

        $this->assertSame([$kept->id], DB::table('ledger_entries')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all());
    }

    public function test_accounts_may_be_named_by_code_and_an_unknown_code_or_contact_is_refused(): void
    {
        $byCode = app(Posting::class)->post(new EntryInput(new Source('journal_draft', 1, 'posted'), '2026-01-02', 'By code', 'journal', [
            new LineInput('6010', 1000), new LineInput('1010', -1000),
        ]));
        $this->assertSame($this->accountIds['6010'], LedgerLine::query()->where('entry_id', $byCode->id)->where('line_no', 1)->value('account_id'));

        try {
            app(Posting::class)->post(new EntryInput(new Source('journal_draft', 2, 'posted'), '2026-01-02', 'Unknown', 'journal', [
                new LineInput('6999', 1000), new LineInput('1010', -1000, 999),
            ]));
            $this->fail('An unknown account and an unknown contact must be refused.');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::UNKNOWN_ACCOUNT, Reasons::UNKNOWN_CONTACT], $refused->reasons());
            $this->assertStringContainsString('Line 1 names account 6999, which is not in the chart.', $refused->getMessage());
        }
    }

    public function test_every_refusal_that_applies_is_given_with_a_plain_sentence(): void
    {
        try {
            app(Posting::class)->post(new EntryInput(new Source('journal_draft', 1, 'posted'), '2026-01-02', 'Wrong in two ways', 'journal', [
                new LineInput($this->accountIds['2100'], -2500),
                new LineInput($this->accountIds['6050'], 2400),
            ]));
            $this->fail('Refused');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::UNBALANCED, Reasons::CONTACT_REQUIRED], $refused->reasons());
            $this->assertSame('The lines do not add up to zero: the credits are $1.00 more than the debits. Line 1 is on 2100 Accounts payable and names no vendor.', $refused->getMessage());
            $this->assertSame([null, 1], array_map(static fn ($refusal) => $refusal->line, $refused->refusals()), 'a refusal about one line names it, for the screen to mark');
        }

        $this->assertSame(0, DB::table('ledger_entries')->count());
    }

    public function test_a_later_version_registers_a_posting_rule_of_its_own(): void
    {
        app(PostingChecks::class)->register(new class implements PostingCheck
        {
            public function check(PostingContext $context): array
            {
                return $context->entry->memo === 'Not on Sundays' ? [new Refusal('closed_on_sundays', 'No entries on Sundays.')] : [];
            }
        });

        try {
            app(Posting::class)->post(new EntryInput(new Source('journal_draft', 1, 'posted'), '2026-01-04', 'Not on Sundays', 'journal', $this->rent()->lines));
            $this->fail('The registered rule must refuse it.');
        } catch (Refused $refused) {
            $this->assertSame(['closed_on_sundays'], $refused->reasons());
        }

        $this->assertSame('J-0001', app(Posting::class)->post($this->rent())->number);
    }

    public function test_the_kind_chooses_the_sequence_and_a_later_version_adds_its_own(): void
    {
        $sequences = app(Sequences::class);
        $this->assertSame('opening', $sequences->forKind('opening'));
        $this->assertSame('journal', $sequences->forKind('journal'));
        $this->assertSame('journal', $sequences->forKind('reversal'));
        $this->assertSame('journal', $sequences->forKind('anything_unmapped'));

        $sequences->define('invoice_entry', 'IE-', 5, true);
        $sequences->useForKind('invoice', 'invoice_entry');

        $this->assertSame('IE-2026-00001', app(Posting::class)->post($this->rent(1, '2026-01-02', 1000, 'invoice'))->number);
        $this->assertSame('IE-2026-00002', app(Posting::class)->post($this->rent(2, '2026-03-02', 1000, 'invoice'))->number);
        $this->assertSame('IE-2027-00001', app(Posting::class)->post($this->rent(3, '2027-01-04', 1000, 'invoice'))->number);
        $this->assertSame('J-0001', app(Posting::class)->post($this->rent(4))->number);

        [$exit, $output] = $this->artisanRun('anvil:ledger:check');
        $this->assertSame(0, $exit, $output);
    }
}
