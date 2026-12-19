<?php

namespace Tests\Feature\Ledger;

use App\Contacts\Contacts;
use App\History\Action;
use App\Journal\JournalDrafts;
use App\Ledger\ChartOfAccounts;
use App\Ledger\EntryInput;
use App\Ledger\FiscalYear;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Posting;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Ledger\Reversal;
use App\Ledger\Source;
use App\Ledger\YearClose;
use App\Models\LedgerEntry;
use App\Models\LockChange;
use App\Opening\OpeningBalances;
use App\Opening\OpeningEntry;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ChecksLedgerInvariants;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * The framework plan's "Done when" rules that the other ledger tests do not
 * already pin down one by one (the stress set, LedgerStressTest, covers them
 * all again on random books):
 *
 *  - every refusal of every ledger service writes nothing at all: no entry,
 *    line, number, lock change, history line, draft, account or contact;
 *  - the lock holds on its own date, for posting, reversing, a draft and the
 *    opening entry, and the day after it is open; reopening opens it again,
 *    and every close and reopen is in lock_changes and the history;
 *  - fiscal years close in order: the year close of a later year waits for
 *    the open one, as a plain close does;
 *  - Lock::openYear() and the year-end rule with a fiscal year that does not
 *    start in January.
 */
class LedgerDoneWhenTest extends TestCase
{
    use ChecksLedgerInvariants;
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
    }

    private function open(string $date = '2026-01-01'): LedgerEntry
    {
        $this->stepOn($date);

        return app(OpeningBalances::class)->enter($date, $this->larkspurLines(self::larkspurYear()['entries'][0]['lines']));
    }

    private function rent(int $source, string $date, int $amount = 85000): EntryInput
    {
        return new EntryInput(new Source('done_when', $source, 'posted'), $date, 'Workshop rent', 'journal', [
            new LineInput($this->accountIds['6010'], $amount, $this->contactIds['cedar']),
            new LineInput($this->accountIds['1010'], -$amount),
        ]);
    }

    /** The attempt is refused for this reason and writes nothing at all. */
    private function assertRefusedAndNothingWritten(\Closure $attempt, string $reason, string $what): void
    {
        $before = $this->ledgerSnapshot();

        try {
            $attempt();
            $this->fail("{$what} must be refused as {$reason}.");
        } catch (Refused $refused) {
            $this->assertContains($reason, $refused->reasons(), "{$what}: ".$refused->getMessage());
        }

        $this->assertNothingWritten($before, $what);
    }

    public function test_an_entry_turned_around_by_another_source_is_not_reversed_again(): void
    {
        // A reversal's own source event makes a retried reversal return the first; the "reversed once" rule
        // is what stops a reversal of an entry another source already turned around (a voided document, say).
        $this->open();
        $this->stepOn('2026-01-15');
        $entry = app(Posting::class)->post($this->rent(1, '2026-01-15'));
        $this->stepOn('2026-01-16');
        $voided = app(Posting::class)->post(new EntryInput(new Source('done_when_void', 1, 'voided'), '2026-01-16', 'Voided', 'journal', [
            new LineInput($this->accountIds['6010'], -85000, $this->contactIds['cedar']),
            new LineInput($this->accountIds['1010'], 85000),
        ], $entry->id));

        $this->assertRefusedAndNothingWritten(static fn () => app(Reversal::class)->reverse($entry, '2026-01-16'), Reasons::ALREADY_REVERSED, 'reversing an entry another source turned around');
        $this->assertSame([$voided->id], LedgerEntry::query()->where('reverses_entry_id', $entry->id)->pluck('id')->all());
        $this->assertTheLedgerInvariantsHold(['2026-01-31']);
    }

    public function test_an_account_retired_today_takes_no_line_today_whatever_the_entry_date(): void
    {
        $this->open();
        $this->stepOn('2026-01-20');
        app(ChartOfAccounts::class)->retire($this->accountIds['6050']);
        $supplies = fn (string $date, int $source): EntryInput => new EntryInput(new Source('done_when', $source, 'posted'), $date, 'Paper', 'journal', [
            new LineInput($this->accountIds['6050'], 2500),
            new LineInput($this->accountIds['1010'], -2500),
        ]);

        // The same day as the retirement, dated that day or before it: refused.
        $this->assertRefusedAndNothingWritten(fn () => app(Posting::class)->post($supplies('2026-01-20', 1)), Reasons::RETIRED_ACCOUNT, 'a line on an account retired today');
        $this->assertRefusedAndNothingWritten(fn () => app(Posting::class)->post($supplies('2026-01-10', 2)), Reasons::RETIRED_ACCOUNT, 'a line dated before the day an account was retired, posted that day');

        // Restored, it takes lines again.
        app(ChartOfAccounts::class)->restore($this->accountIds['6050']);
        $this->assertSame('J-0001', app(Posting::class)->post($supplies('2026-01-10', 3))->number);
        $this->assertTheLedgerInvariantsHold(['2026-01-31']);
    }

    public function test_every_refusal_of_every_ledger_service_writes_nothing_at_all(): void
    {
        $opening = $this->open();
        $this->stepOn('2026-02-03');
        $posting = app(Posting::class);
        $drafts = app(JournalDrafts::class);
        $entry = $posting->post($this->rent(1, '2026-01-15'));
        $reversed = $posting->post($this->rent(2, '2026-01-16'));
        app(Reversal::class)->reverse($reversed, '2026-01-17', 'Reversed once');
        $posted = $drafts->create('2026-01-20', 'Posted draft', $this->larkspurDraftLines([['account' => '6050', 'amount' => 2500], ['account' => '1010', 'amount' => -2500]]));
        $drafts->post($posted);
        $draft = $drafts->create('2026-01-21', 'Open draft', $this->larkspurDraftLines([['account' => '6050', 'amount' => 900], ['account' => '1010', 'amount' => -800]]));
        $this->stepOn('2026-02-03');
        app(Lock::class)->close('2026-01-31');
        $this->stepOn('2026-02-03');
        $cash = $this->accountIds['1010'];
        $rent = $this->accountIds['6010'];
        $line = static fn (int|string $account, int $amount, ?int $contact = null): LineInput => new LineInput($account, $amount, $contact);
        $post = fn (array $lines, string $date = '2026-02-02', string $kind = 'journal'): \Closure => fn () => $posting->post(new EntryInput(new Source('done_when', 99, 'posted'), $date, 'Refused', $kind, $lines));

        $attempts = [
            'one line' => [$post([$line($rent, 100)]), Reasons::FEWER_THAN_TWO_LINES],
            'a zero line' => [$post([$line($rent, 100), $line($cash, -100), $line($cash, 0)]), Reasons::ZERO_AMOUNT],
            'unbalanced' => [$post([$line($rent, 100), $line($cash, -99)]), Reasons::UNBALANCED],
            'an unknown account' => [$post([$line(424242, 100), $line($cash, -100)]), Reasons::UNKNOWN_ACCOUNT],
            'a retired account' => [$post([$line($this->accountIds['6110'], 100), $line($cash, -100)]), Reasons::RETIRED_ACCOUNT],
            'an unknown contact' => [$post([$line($rent, 100, 424242), $line($cash, -100)]), Reasons::UNKNOWN_CONTACT],
            'receivables without a contact' => [$post([$line($this->accountIds['1200'], 100), $line($cash, -100)]), Reasons::CONTACT_REQUIRED],
            'payables without a contact' => [$post([$line($this->accountIds['2100'], -100), $line($cash, 100)]), Reasons::CONTACT_REQUIRED],
            'on the lock date' => [$post([$line($rent, 100), $line($cash, -100)], '2026-01-31'), Reasons::DATE_IN_CLOSED_BOOKS],
            'before the books start' => [$post([$line($rent, 100), $line($cash, -100)], '2025-12-31'), Reasons::BEFORE_BOOKS_START],
            'a reversal on the lock date' => [static fn () => app(Reversal::class)->reverse($entry, '2026-01-31'), Reasons::DATE_IN_CLOSED_BOOKS],
            'a reversal before its original' => [static fn () => app(Reversal::class)->reverse($entry, '2026-01-14'), Reasons::REVERSAL_BEFORE_ORIGINAL],
            'a second, different reversal' => [static fn () => app(Reversal::class)->reverse($reversed, '2026-02-02', 'Again'), Reasons::ALREADY_REVERSED],
            'the opening entry reversed in closed books' => [static fn () => app(Reversal::class)->reverse($opening, '2026-02-02'), Reasons::OPENING_ENTRY_LOCKED],
            'the opening entry corrected in closed books' => [fn () => app(OpeningEntry::class)->correct('2026-01-01', $this->larkspurLines(self::larkspurYear()['entries'][0]['lines'])), Reasons::OPENING_ENTRY_LOCKED],
            'a draft that does not balance' => [static fn () => $drafts->post($draft), Reasons::UNBALANCED],
            'a draft changed elsewhere' => [static fn () => $drafts->update($draft, $draft->version + 1, '2026-01-22', 'Stale', []), Reasons::DRAFT_CHANGED_ELSEWHERE],
            'a posted draft changed' => [static fn () => $drafts->update($posted, $posted->version, '2026-01-22', 'Too late', []), Reasons::DRAFT_POSTED],
            'a posted draft discarded' => [static fn () => $drafts->discard($posted), Reasons::DRAFT_POSTED],
            'a close that is not a month end' => [static fn () => app(Lock::class)->close('2026-01-20'), Reasons::NOT_A_MONTH_END],
            'a close not later than the lock' => [static fn () => app(Lock::class)->close('2025-12-31'), Reasons::NOT_LATER_THAN_LOCK],
            'a close of a month not ended' => [static fn () => app(Lock::class)->close('2026-02-28'), Reasons::PERIOD_NOT_ENDED],
            'a reopen without a reason' => [static fn () => app(Lock::class)->reopen(null, ''), Reasons::REASON_REQUIRED],
            'a reopen that is not earlier' => [static fn () => app(Lock::class)->reopen('2026-01-31', 'Why'), Reasons::NOT_EARLIER_THAN_LOCK],
            'a year close of a year not ended' => [static fn () => app(YearClose::class)->close(2026), Reasons::PERIOD_NOT_ENDED],
            'an account code used' => [static fn () => app(ChartOfAccounts::class)->create(['code' => '6010', 'name' => 'Again', 'type' => 'expense', 'subtype' => 'expense']), Reasons::CODE_USED],
            'an account retired with a balance' => [static fn () => app(ChartOfAccounts::class)->retire($cash), Reasons::RETIRE_WITH_BALANCE],
            'an account type changed with lines' => [static fn () => app(ChartOfAccounts::class)->change($rent, ['type' => 'asset', 'subtype' => 'other_asset']), Reasons::TYPE_FIXED],
            'a role moved to an account with lines' => [static fn () => app(ChartOfAccounts::class)->change($cash, ['role' => 'receivables', 'type' => 'asset', 'subtype' => 'receivable']), Reasons::ROLE_NEEDS_UNUSED_ACCOUNT],
            'a contact that is neither' => [static fn () => app(Contacts::class)->create(['name' => 'Nobody', 'is_customer' => false, 'is_vendor' => false]), Reasons::CUSTOMER_OR_VENDOR],
        ];

        foreach ($attempts as $what => [$attempt, $reason]) {
            $this->assertRefusedAndNothingWritten($attempt, $reason, $what);
        }

        $this->assertTheLedgerInvariantsHold(['2026-01-31', '2026-02-03']);
    }

    public function test_the_lock_holds_on_its_own_date_for_posting_reversing_drafts_and_the_opening_entry_and_reopening_opens_it(): void
    {
        $opening = $this->open();
        $this->stepOn('2026-03-02');
        $entry = app(Posting::class)->post($this->rent(1, '2026-01-31'));
        $this->stepOn('2026-03-02');
        app(Lock::class)->close('2026-01-31');
        $this->stepOn('2026-03-02');

        // On the lock date: refused. The day after: open.
        $this->assertRefusedAndNothingWritten(fn () => app(Posting::class)->post($this->rent(2, '2026-01-31')), Reasons::DATE_IN_CLOSED_BOOKS, 'posting on the lock date');
        $this->assertRefusedAndNothingWritten(static fn () => app(Reversal::class)->reverse($entry, '2026-01-31'), Reasons::DATE_IN_CLOSED_BOOKS, 'reversing on the lock date');
        $draft = app(JournalDrafts::class)->create('2026-01-31', 'Dated in closed books', $this->larkspurDraftLines([['account' => '6050', 'amount' => 900], ['account' => '1010', 'amount' => -900]]));
        $this->assertRefusedAndNothingWritten(static fn () => app(JournalDrafts::class)->post($draft), Reasons::DATE_IN_CLOSED_BOOKS, 'a draft dated on the lock date');
        $this->assertRefusedAndNothingWritten(static fn () => app(Reversal::class)->reverse($opening, '2026-02-01'), Reasons::OPENING_ENTRY_LOCKED, 'reversing the opening entry once its date is closed');

        $this->assertSame('J-0002', app(Posting::class)->post($this->rent(3, '2026-02-01'))->number, 'the day after the lock date is open');
        $this->assertSame('J-0003', app(Reversal::class)->reverse($entry, '2026-02-01')->number, 'an entry in closed books is reversed by one dated after the lock date');

        // Reopening allows them, and both changes are rows of lock_changes and lines of the history.
        app(Lock::class)->reopen(null, 'The January bills came late');
        $this->assertSame('J-0004', app(JournalDrafts::class)->post($draft)->number);
        $this->assertSame('J-0005', app(Posting::class)->post($this->rent(2, '2026-01-31'))->number);
        $corrected = app(OpeningEntry::class)->correct('2026-01-01', $this->larkspurLines(self::larkspurYear()['entries'][0]['lines']));
        $this->assertSame('OB-0002', $corrected->number);

        $this->assertSame([[LockChange::CLOSE, '2026-01-31'], [LockChange::REOPEN, null]], LockChange::query()->orderBy('id')->get()->map(static fn (LockChange $change): array => [$change->kind, $change->closed_through])->all());
        $this->assertSame([Action::BOOKS_CLOSED, Action::BOOKS_REOPENED], DB::table('activity_history')->where('subject_type', Action::SUBJECT_LOCK)->orderBy('id')->pluck('action')->all());
        $this->assertTheLedgerInvariantsHold(['2026-01-31', '2026-02-28']);
    }

    public function test_fiscal_years_close_in_order_a_later_year_waits_for_the_open_one(): void
    {
        $this->open();
        $this->stepOn('2028-02-01');

        // 2026 is the open year: closing 2027 would pass over December 31, 2026 without 2026's checklist.
        $this->assertSame(2026, app(Lock::class)->openYear(null));
        $this->assertRefusedAndNothingWritten(static fn () => app(YearClose::class)->close(2027), Reasons::YEAR_END_NEEDS_YEAR_CLOSE, 'closing 2027 while 2026 is open');

        // A draft dated in 2026 is what 2026's checklist would have stopped.
        $draft = app(JournalDrafts::class)->create('2026-06-30', 'Forgotten', []);
        $this->assertRefusedAndNothingWritten(static fn () => app(YearClose::class)->close(2027), Reasons::YEAR_END_NEEDS_YEAR_CLOSE, 'closing 2027 with a 2026 draft');
        app(JournalDrafts::class)->discard($draft);

        app(YearClose::class)->close(2026);
        $this->assertSame(2027, app(Lock::class)->openYear(app(Lock::class)->closedThrough()));
        $this->assertSame('2027-12-31', app(YearClose::class)->close(2027)->closed_through, 'then 2027 closes');
    }

    public function test_the_year_end_rule_and_the_open_year_with_a_fiscal_year_from_july(): void
    {
        $this->app->bind(FiscalYear::class, static fn (): FiscalYear => new FiscalYear(7));
        $lock = app(Lock::class);
        $this->assertNull($lock->openYear(null), 'no opening entry: no open year');

        // Books moved in mid-year: September 15, 2025, in the fiscal year July 2025 to June 2026 (2026).
        $this->open('2025-09-15');
        $this->stepOn('2026-08-03');
        $this->assertSame(2026, $lock->openYear(null));

        $this->assertRefusedAndNothingWritten(static fn () => $lock->close('2026-06-30'), Reasons::YEAR_END_NEEDS_YEAR_CLOSE, 'a plain close through the fiscal year\'s last day');
        $this->assertRefusedAndNothingWritten(static fn () => $lock->close('2026-07-31'), Reasons::YEAR_END_NEEDS_YEAR_CLOSE, 'a plain close past the open year\'s last day');
        $lock->close('2026-05-31');
        $this->assertSame(2026, $lock->openYear('2026-05-31'));
        $this->assertRefusedAndNothingWritten(static fn () => $lock->close('2026-07-31'), Reasons::YEAR_END_NEEDS_YEAR_CLOSE, 'still past the open year\'s last day');

        app(YearClose::class)->close(2026);
        $this->assertSame('2026-06-30', $lock->closedThrough());
        $this->assertSame(2027, $lock->openYear('2026-06-30'));
        $this->assertSame('2026-07-31', $lock->close('2026-07-31')->closed_through);

        // Reopening back over the year end makes 2026 the open year again, and names it.
        $reopen = $lock->reopen('2026-03-31', 'A spring bill came late');
        $this->assertSame(2026, $reopen->fiscal_year);
        $this->assertSame(2026, $lock->openYear('2026-03-31'));
        $this->assertRefusedAndNothingWritten(static fn () => $lock->close('2026-07-31'), Reasons::YEAR_END_NEEDS_YEAR_CLOSE, 'after the reopen, past the open year\'s last day again');
        $this->assertRefusedAndNothingWritten(static fn () => app(YearClose::class)->close(2027), Reasons::YEAR_END_NEEDS_YEAR_CLOSE, 'the year after the open one');
    }
}
