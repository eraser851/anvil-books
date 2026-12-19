<?php

namespace Tests\Feature\Ledger;

use App\History\Action;
use App\Journal\JournalDrafts;
use App\Ledger\EntryInput;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Source;
use App\Ledger\YearClose;
use App\Models\HistoryEntry;
use App\Models\LockChange;
use App\Opening\OpeningEntry;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * The lock date and the year close (section F): closing through a month end,
 * the year close and its checklist, reopening with a reason; what each
 * refuses; that each change is one row of lock_changes and one history line;
 * and "is this date open" and "the first open date".
 */
class LockAndYearCloseTest extends TestCase
{
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
    }

    private function open(): void
    {
        $this->stepOn('2026-01-01');
        app(OpeningEntry::class)->enter('2026-01-01', $this->larkspurLines(self::larkspurYear()['entries'][0]['lines']));
    }

    private function refusedFor(\Closure $attempt): array
    {
        $before = [DB::table('lock_changes')->count(), DB::table('activity_history')->count()];

        try {
            $attempt();
        } catch (Refused $refused) {
            $this->assertSame($before, [DB::table('lock_changes')->count(), DB::table('activity_history')->count()], 'a refusal writes nothing');

            return $refused->reasons();
        }

        $this->fail('It must be refused.');
    }

    public function test_the_open_dates_follow_the_start_date_and_the_lock(): void
    {
        $lock = app(Lock::class);
        $this->assertNull($lock->closedThrough());
        $this->assertNull($lock->firstOpenDate(), 'no opening entry, nothing closed: every date is open');
        $this->assertTrue($lock->isOpen('2020-01-01'));

        $this->open();
        $this->assertSame('2026-01-01', $lock->booksStart());
        $this->assertSame('2026-01-01', $lock->firstOpenDate());

        $this->stepOn('2026-02-03');
        $change = $lock->close('2026-01-31');

        $this->assertSame('2026-01-31', $lock->closedThrough());
        $this->assertFalse($lock->isOpen('2026-01-31'));
        $this->assertTrue($lock->isOpen('2026-02-01'));
        $this->assertSame('2026-02-01', $lock->firstOpenDate());

        $this->assertSame([LockChange::CLOSE, '2026-01-31', null, null, null, 1], [$change->kind, $change->closed_through, $change->fiscal_year, $change->reason, $change->checklist, $change->changed_by]);
        $history = HistoryEntry::query()->where('subject_type', Action::SUBJECT_LOCK)->sole();
        $this->assertSame([Action::BOOKS_CLOSED, $change->id, ['closed_through' => null]], [$history->action, $history->subject_id, $history->old_values]);
        $this->assertSame('2026-01-31', $history->new_values['closed_through']);
    }

    public function test_a_close_is_through_a_passed_month_end_later_than_the_lock_and_not_a_year_end(): void
    {
        $lock = app(Lock::class);
        $this->open();
        $this->stepOn('2026-06-02');

        $this->assertSame([Reasons::NOT_A_MONTH_END], $this->refusedFor(static fn () => $lock->close('2026-05-15')));
        $this->assertSame([Reasons::PERIOD_NOT_ENDED], $this->refusedFor(static fn () => $lock->close('2026-06-30')));

        $lock->close('2026-03-31');
        $this->assertSame([Reasons::NOT_LATER_THAN_LOCK], $this->refusedFor(static fn () => $lock->close('2026-02-28')));
        $this->assertSame([Reasons::NOT_LATER_THAN_LOCK], $this->refusedFor(static fn () => $lock->close('2026-03-31')));

        $this->stepOn('2027-02-01');
        $this->assertSame([Reasons::YEAR_END_NEEDS_YEAR_CLOSE], $this->refusedFor(static fn () => $lock->close('2026-12-31')));
    }

    public function test_a_close_never_passes_over_the_last_day_of_a_year_that_is_not_closed(): void
    {
        $lock = app(Lock::class);
        $this->open();
        $this->stepOn('2027-03-02');

        $this->assertSame(2026, $lock->openYear(null), 'nothing closed: the year of the books\' start');
        $this->assertSame([Reasons::YEAR_END_NEEDS_YEAR_CLOSE], $this->refusedFor(static fn () => $lock->close('2027-01-31')));

        $lock->close('2026-11-30');
        $this->assertSame(2026, $lock->openYear('2026-11-30'));
        $this->assertSame([Reasons::YEAR_END_NEEDS_YEAR_CLOSE], $this->refusedFor(static fn () => $lock->close('2027-02-28')));

        app(YearClose::class)->close(2026);
        $this->assertSame(2027, $lock->openYear($lock->closedThrough()));
        $this->assertSame('2027-01-31', $lock->close('2027-01-31')->closed_through, 'once the year is closed, the next year\'s months close');
    }

    public function test_a_reopen_needs_a_reason_and_an_earlier_month_end_and_names_a_year_it_passes_back_over(): void
    {
        $lock = app(Lock::class);
        $this->open();
        $this->stepOn('2026-02-03');

        $this->assertSame([Reasons::NOT_EARLIER_THAN_LOCK], $this->refusedFor(static fn () => $lock->reopen(null, 'Nothing is closed')));

        $lock->close('2026-01-31');
        $this->assertSame([Reasons::REASON_REQUIRED], $this->refusedFor(static fn () => $lock->reopen(null, "  \n ")));
        $this->assertSame([Reasons::NOT_A_MONTH_END, Reasons::NOT_EARLIER_THAN_LOCK], $this->refusedFor(static fn () => $lock->reopen('2026-02-14', 'Why')));

        $reopen = $lock->reopen(null, '  A bill for January came late.  ');
        $this->assertSame([LockChange::REOPEN, null, null, 'A bill for January came late.'], [$reopen->kind, $reopen->closed_through, $reopen->fiscal_year, $reopen->reason]);
        $this->assertNull($lock->closedThrough());
        $this->assertSame(Action::BOOKS_REOPENED, HistoryEntry::query()->where('subject_id', $reopen->id)->where('subject_type', Action::SUBJECT_LOCK)->sole()->action);
    }

    public function test_the_year_close_runs_its_checklist_and_refuses_while_a_draft_is_dated_in_the_year(): void
    {
        $this->open();
        $this->stepOn('2026-12-20');
        $draft = app(JournalDrafts::class)->create('2026-12-20', 'Not posted yet', []);
        $this->stepOn('2027-01-12');

        $checklist = app(YearClose::class)->checklist(2026);
        $this->assertSame(['trial_balance_balances', 'drafts_dated_in_year', 'opening_entry_exists', 'fingerprint_check_passes'], array_keys($checklist));
        $this->assertSame(1, $checklist['drafts_dated_in_year']->value);
        $this->assertFalse($checklist['drafts_dated_in_year']->passes);

        try {
            app(YearClose::class)->close(2026);
            $this->fail('A draft dated in the year must stop the close.');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::CHECKLIST_FAILED], $refused->reasons());
            $this->assertSame('1 journal draft dated in fiscal year 2026 is not posted: post or discard it first.', $refused->getMessage());
        }

        app(JournalDrafts::class)->discard($draft);
        $close = app(YearClose::class)->close(2026);

        $this->assertSame([LockChange::YEAR_CLOSE, '2026-12-31', 2026], [$close->kind, $close->closed_through, $close->fiscal_year]);
        $this->assertSame(['trial_balance_balances' => true, 'drafts_dated_in_year' => 0, 'opening_entry_exists' => true, 'fingerprint_check_passes' => true], $close->checklist);

        $record = HistoryEntry::query()->where('subject_type', Action::SUBJECT_LOCK)->where('subject_id', $close->id)->sole()->new_values['record'];
        $this->assertSame(['entries_posted' => 1, 'last_number' => 'OB-0001', 'trial_balance_totals' => [4425555, 4425555], 'net_income_of_the_year' => 0], $record);

        // Closed: nothing dated in 2026 posts, and closing the same year again is refused.
        $this->assertSame([Reasons::NOT_LATER_THAN_LOCK], $this->refusedFor(static fn () => app(YearClose::class)->close(2026)));
    }

    public function test_the_year_close_without_an_opening_entry_or_with_a_broken_ledger_is_refused(): void
    {
        $this->stepOn('2026-01-02');
        app(Posting::class)->post(new EntryInput(new Source('journal_draft', 1, 'posted'), '2026-01-02', 'Rent', 'journal', [
            new LineInput($this->accountIds['6010'], 85000), new LineInput($this->accountIds['1010'], -85000),
        ]));
        // ledger-write-ok: a test breaks the chain of a copy
        DB::table('ledger_entries')->update(['memo' => 'Changed outside the app']);
        $this->stepOn('2027-01-12');

        try {
            app(YearClose::class)->close(2026);
            $this->fail('Refused');
        } catch (Refused $refused) {
            $this->assertSame([Reasons::CHECKLIST_FAILED, Reasons::CHECKLIST_FAILED], $refused->reasons());
            $this->assertStringContainsString('There is no opening entry', $refused->getMessage());
            $this->assertStringContainsString('The ledger check found 1 fault', $refused->getMessage());
        }

        $this->assertSame(0, DB::table('lock_changes')->count());
    }

    public function test_a_lock_change_joins_the_callers_transaction(): void
    {
        $this->open();
        $this->stepOn('2026-02-03');

        DB::beginTransaction();
        app(Lock::class)->close('2026-01-31');
        $this->assertSame(1, DB::transactionLevel());
        DB::rollBack();

        $this->assertNull(app(Lock::class)->closedThrough());
    }
}
