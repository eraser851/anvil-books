<?php

namespace Tests\Feature\Ledger;

use App\History\Action;
use App\Journal\JournalDrafts;
use App\Ledger\ChartOfAccounts;
use App\Ledger\LedgerCheck;
use App\Ledger\LineInput;
use App\Ledger\Lock;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Ledger\Refused;
use App\Ledger\Reports\TrialBalance;
use App\Ledger\Reversal;
use App\Ledger\YearClose;
use App\Models\HistoryEntry;
use App\Models\JournalDraft;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use App\Opening\OpeningBalances;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\ReplaysTheLarkspurYear;
use Tests\TestCase;

/**
 * A journal draft with "Reverse on" (the recurring documents plan's section
 * M): posting writes the entry and its reversal together or not at all, what
 * is refused, what a page asks first, and what the closes and the ledger check
 * make of the pair. Its locks are PostingLockOrderTest's, two processes at once
 * LedgerTwoProcessTest's, and the story of an accrual LarkspurRecurringReplayTest's.
 */
class ReversingEntriesTest extends TestCase
{
    use ReplaysTheLarkspurYear;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInTheOwner();
        $this->loadTheLarkspurChart();
        $this->stepOn('2026-01-01');
        app(OpeningBalances::class)->enter('2026-01-01', $this->larkspurLines(self::larkspurYear()['entries'][0]['lines']));
        $this->stepOn('2026-12-31');
    }

    private function drafts(): JournalDrafts
    {
        return app(JournalDrafts::class);
    }

    /** @return list<array{account_id: int, amount_minor: int, contact_id: int, memo: string|null}> */
    private function lines(int $amount = 15000): array
    {
        return [
            ['account_id' => $this->accountIds['6010'], 'amount_minor' => $amount, 'contact_id' => $this->contactIds['cedar'], 'memo' => 'December'],
            ['account_id' => $this->accountIds['2300'], 'amount_minor' => -$amount, 'contact_id' => $this->contactIds['cedar'], 'memo' => null],
        ];
    }

    private function draft(?string $reverseOn = '2027-01-01', ?string $date = '2026-12-31'): JournalDraft
    {
        return $this->drafts()->create($date, 'Rent, not yet billed', $this->lines(), null, $reverseOn);
    }

    /** @return list<int> how many rows there are of everything a post could write, and the next number */
    private static function rows(): array
    {
        return [
            ...array_map(static fn (string $table): int => DB::table($table)->count(), ['ledger_entries', 'ledger_lines', 'journal_drafts', 'journal_draft_lines', 'activity_history']),
            (int) DB::table('sequences')->where('key', 'journal')->value('next_number'),
        ];
    }

    /** @param Closure(): mixed $attempt @return list<string> the reasons, with nothing written */
    private function refusedFor(Closure $attempt): array
    {
        $before = self::rows();

        try {
            $attempt();
            $this->fail('Refused');
        } catch (Refused $refused) {
            $this->assertSame($before, self::rows());

            return $refused->reasons();
        }
    }

    public function test_posting_writes_the_entry_and_its_reversal_each_naming_the_other(): void
    {
        $draft = $this->draft();
        $last = (int) DB::table('activity_history')->max('id');
        $entry = $this->drafts()->post($draft);
        $reversal = $entry->reversedBy;

        $this->assertSame(['J-0001', 'journal', '2026-12-31', 'Rent, not yet billed', null, 'journal_draft', $draft->id, 'posted'], [$entry->number, $entry->kind, $entry->entry_date, $entry->memo, $entry->reverses_entry_id, $entry->source_type, $entry->source_id, $entry->source_event]);
        $this->assertSame(['J-0002', 'reversal', '2027-01-01', 'Reverses J-0001', $entry->id, 'ledger_entry', $entry->id, 'reversed'], [$reversal->number, $reversal->kind, $reversal->entry_date, $reversal->memo, $reversal->reverses_entry_id, $reversal->source_type, $reversal->source_id, $reversal->source_event]);
        $this->assertSame($entry->id, $reversal->reverses->id);
        $this->assertEquals($entry->posted_at, $reversal->posted_at, 'both recorded on the day of posting');

        $fresh = $draft->fresh();
        $this->assertSame([$entry->id, '2027-01-01'], [$fresh->posted_entry_id, $fresh->reverse_on]);

        $history = HistoryEntry::query()->where('id', '>', $last)->orderBy('id')->get();
        $this->assertSame([Action::ENTRY_POSTED, Action::ENTRY_REVERSED, Action::DRAFT_POSTED], $history->pluck('action')->all());
        $this->assertCount(1, $history->pluck('batch')->unique());
        $this->assertNotNull($history[0]->batch);
        $this->assertEquals(['posted_entry_id' => $entry->id, 'number' => 'J-0001', 'reversed_by' => 'J-0002'], $history[2]->new_values);

        // The second entry is the one a reversal by hand writes, but for what is its own.
        $byHand = app(Reversal::class)->reverse($this->drafts()->post($this->draft(null)), '2027-01-01');
        $own = array_flip(['id', 'number', 'memo', 'source_id', 'reverses_entry_id', 'posted_at', 'fingerprint']);
        $this->assertSame(array_diff_key($byHand->fresh()->getAttributes(), $own), array_diff_key($reversal->fresh()->getAttributes(), $own));
        $plain = static fn (LedgerEntry $of): array => $of->lines()->get()->map(static fn (LedgerLine $line): array => $line->only(['line_no', 'account_id', 'amount_minor', 'contact_id', 'memo', 'entry_date']))->all();
        $this->assertSame($plain($byHand), $plain($reversal));
        $this->assertSame([-15000, 15000], array_column($plain($reversal), 'amount_minor'));
        $this->assertSame([], app(LedgerCheck::class)->run());
    }

    public function test_posting_again_gives_the_same_two_and_writes_nothing(): void
    {
        $draft = $this->draft();
        $first = $this->drafts()->post($draft);
        $before = self::rows();
        $this->stepOn('2027-01-05');

        foreach ([$draft, $draft->id, $draft->fresh()] as $again) {
            $entry = $this->drafts()->post($again);
            $this->assertSame([$first->id, $first->reversedBy->id, false], [$entry->id, $entry->reversedBy->id, $entry->wasRecentlyCreated]);
        }

        $this->assertSame($before, self::rows());
    }

    public function test_a_failure_while_the_reversal_is_written_leaves_neither(): void
    {
        $draft = $this->draft();
        $before = self::rows();
        Event::listen('eloquent.creating: '.LedgerEntry::class, static function (LedgerEntry $entry): void {
            if ($entry->kind === Reversal::KIND) {
                throw new RuntimeException('The disk is full.');
            }
        });

        try {
            $this->drafts()->post($draft);
            $this->fail('Thrown');
        } catch (RuntimeException $error) {
            $this->assertSame('The disk is full.', $error->getMessage());
        }

        $this->assertSame($before, self::rows());
        $this->assertNull($draft->fresh()->posted_entry_id);

        // Nothing is in the way of posting it afterwards, and no number was lost.
        Event::forget('eloquent.creating: '.LedgerEntry::class);
        $this->assertSame(['J-0001', 'J-0002'], [($entry = $this->drafts()->post($draft))->number, $entry->reversedBy->number]);
    }

    public function test_a_date_that_is_not_after_the_entrys_is_saved_and_refused_when_posted(): void
    {
        foreach (['2026-12-31' => 'December 31, 2026', '2026-12-30' => 'December 30, 2026'] as $date => $words) {
            $draft = $this->draft($date);
            $this->assertSame([Reasons::REVERSE_ON_NOT_AFTER_ENTRY], $this->refusedFor(fn () => $this->drafts()->post($draft)));
            $this->assertSame(
                "The entry is dated December 31, 2026, so it can't be reversed on {$words}. Give a later date in \"Reverse on\", or leave it empty.",
                $this->drafts()->preview($draft)['refusals'][0]->sentence,
            );
            $this->assertSame([null, $date], [$draft->fresh()->posted_entry_id, $draft->fresh()->reverse_on]);
        }

        // Named with what else is missing; with no date of its own there is nothing to compare.
        $draft = $this->drafts()->create('2026-12-31', null, [['account_id' => $this->accountIds['6010']]], null, '2026-12-31');
        $this->assertSame([Reasons::REVERSE_ON_NOT_AFTER_ENTRY, Reasons::ZERO_AMOUNT], $this->refusedFor(fn () => $this->drafts()->post($draft)));
        $undated = $this->draft('2027-01-01', null);
        $this->assertSame([Reasons::DATE_REQUIRED], $this->refusedFor(fn () => $this->drafts()->post($undated)));
    }

    public function test_either_date_in_closed_books_is_refused_and_neither_is_posted(): void
    {
        $this->stepOn('2026-12-31');
        $one = $this->draft('2026-12-01', '2026-11-30');
        $both = $this->draft('2026-11-30', '2026-11-29');
        app(Lock::class)->close('2026-11-30');

        $this->assertSame([Reasons::DATE_IN_CLOSED_BOOKS], $this->refusedFor(fn () => $this->drafts()->post($one)));
        $this->assertSame([Reasons::DATE_IN_CLOSED_BOOKS, Reasons::DATE_IN_CLOSED_BOOKS], $this->refusedFor(fn () => $this->drafts()->post($both)));
        $this->assertSame(
            ['The books are closed through 2026-11-30; the entry is dated 2026-11-29.', 'The books are closed through 2026-11-30; the reversal is dated 2026-11-30.'],
            array_map(static fn (Refusal $refusal): string => $refusal->sentence, $this->drafts()->preview($both)['refusals']),
        );
    }

    public function test_what_is_wrong_with_a_line_is_said_once_for_the_two(): void
    {
        $draft = $this->drafts()->create('2026-12-31', 'Wrong', [
            ['account_id' => $this->accountIds['6110'], 'amount_minor' => 5000],
            ['account_id' => $this->accountIds['1200'], 'amount_minor' => -4900],
        ], null, '2027-01-01');

        $this->assertSame([Reasons::UNBALANCED, Reasons::RETIRED_ACCOUNT, Reasons::CONTACT_REQUIRED], $this->refusedFor(fn () => $this->drafts()->post($draft)));
        $this->assertSame([Reasons::UNBALANCED, Reasons::RETIRED_ACCOUNT, Reasons::CONTACT_REQUIRED], array_map(static fn (Refusal $refusal): string => $refusal->reason, $this->drafts()->preview($draft)['refusals']));
    }

    public function test_a_date_after_today_is_taken_however_far_as_it_is_for_any_entry_and_any_reversal(): void
    {
        // As it was: neither an entry nor a reversal by hand is held to today.
        $ahead = $this->drafts()->post($this->draft(null, '2028-06-30'));
        $this->assertSame('2030-01-01', app(Reversal::class)->reverse($ahead, '2030-01-01')->entry_date);

        $entry = $this->drafts()->post($this->draft('2031-07-04'));
        $this->assertSame('2031-07-04', $entry->reversedBy->entry_date);
        $accrued = fn (string $date): int => (int) DB::table('ledger_lines')->where('account_id', $this->accountIds['2300'])->where('entry_date', '<=', $date)->whereIn('entry_id', [$entry->id, $entry->reversedBy->id])->sum('amount_minor');
        $this->assertSame([-15000, 0], [$accrued('2031-07-03'), $accrued('2031-07-04')]);
        $this->assertSame([], app(LedgerCheck::class)->run());
    }

    public function test_the_entry_is_not_reversed_again_by_hand_before_or_after_the_date(): void
    {
        $entry = $this->drafts()->post($this->draft());

        foreach (['2026-12-31', '2027-01-08'] as $day) {
            $this->stepOn($day);
            $this->assertSame([Reasons::ALREADY_REVERSED], $this->refusedFor(fn () => app(Reversal::class)->reverse($entry, $day, 'The bill has come')));
            $this->post(route('journal.reverse.store', $entry), ['date' => $day, 'memo' => 'The bill has come'])->assertStatus(422)->assertSee('J-0001 has been reversed already. An entry is reversed once.');
        }

        $this->assertSame(2, LedgerEntry::query()->where('source_type', '!=', 'opening')->count());

        // Each one's page names the other, as after a reversal by hand.
        $this->get(route('journal.entry', $entry))->assertOk()->assertSee(route('journal.entry', $entry->reversedBy), false)->assertSee('Reversed by');
        $this->get(route('journal.entry', $entry->reversedBy))->assertOk()->assertSee(route('journal.entry', $entry), false)->assertSee('Reverses');
    }

    public function test_the_draft_keeps_its_date_and_the_history_says_so(): void
    {
        $draft = $this->draft();
        $values = static fn (string $action): array => HistoryEntry::query()->where('action', $action)->orderByDesc('id')->firstOrFail()->only(['old_values', 'new_values']);
        $this->assertSame('2027-01-01', $values(Action::DRAFT_CREATED)['new_values']['reverse_on']);

        // A caller that does not ask for it leaves it: today's page, for one.
        $this->drafts()->update($draft, 1, '2026-12-31', 'Rent', $this->lines());
        $this->assertSame('2027-01-01', $draft->fresh()->reverse_on);
        $this->post(route('journal.update', $draft), ['version' => 2, 'date' => '2026-12-31', 'memo' => 'Rent again', 'action' => 'save', 'lines' => []])->assertRedirect();
        $this->assertSame([3, 'Rent again', '2027-01-01'], [$draft->fresh()->version, $draft->fresh()->memo, $draft->fresh()->reverse_on]);

        $this->drafts()->update($draft, 3, '2026-12-31', 'Rent', $this->lines(), '2027-02-01');
        $this->assertSame(['2027-01-01', '2027-02-01'], [$values(Action::DRAFT_CHANGED)['old_values']['reverse_on'], $values(Action::DRAFT_CHANGED)['new_values']['reverse_on']]);

        $this->drafts()->update($draft, 4, '2026-12-31', 'Rent', $this->lines(), null);
        $this->assertNull($draft->fresh()->reverse_on);
        $entry = $this->drafts()->post($draft);
        $this->assertSame([null, null], [$entry->reversedBy, $this->drafts()->copyFromEntry($entry)->reverse_on]);
    }

    public function test_a_copy_of_an_entry_that_was_turned_around_has_no_date_of_either_kind(): void
    {
        $copy = $this->drafts()->copyFromEntry($this->drafts()->post($this->draft()));

        $this->assertSame([null, null, 'Rent, not yet billed'], [$copy->entry_date, $copy->reverse_on, $copy->memo]);
    }

    public function test_the_question_shows_both_entries_and_writes_nothing(): void
    {
        $draft = $this->draft();
        $before = self::rows();
        $shown = $this->drafts()->preview($draft);
        $this->assertSame($before, self::rows());
        $this->assertSame([], $shown['refusals']);
        $this->assertSame(['2026-12-31', 'Rent, not yet billed', '2027-01-01'], [$shown['entry']['date'], $shown['entry']['memo'], $shown['reversal']['date']]);

        $entry = $this->drafts()->post($draft);
        $posted = static fn (LedgerEntry $of): array => $of->lines()->get()->map(static fn (LedgerLine $line): array => [$line->account_id, $line->amount_minor, $line->contact_id, $line->memo])->all();
        $said = static fn (array $lines): array => array_map(static fn (LineInput $line): array => [$line->account, $line->amountMinor, $line->contactId, $line->memo], $lines);
        $this->assertSame([$posted($entry), $posted($entry->reversedBy)], [$said($shown['entry']['lines']), $said($shown['reversal']['lines'])]);

        $this->assertSame([Reasons::DRAFT_POSTED], array_map(static fn (Refusal $refusal): string => $refusal->reason, $this->drafts()->preview($draft)['refusals']));
        $plain = $this->drafts()->preview($this->draft(null));
        $this->assertSame([[], null], [$plain['refusals'], $plain['reversal']]);
    }

    public function test_a_year_closes_between_the_two_dates_and_only_once_the_draft_is_posted(): void
    {
        $draft = $this->draft();
        $this->stepOn('2027-01-10');
        $this->assertSame([Reasons::CHECKLIST_FAILED], $this->refusedFor(fn () => app(YearClose::class)->close(2026)));
        $this->assertSame(1, app(YearClose::class)->checklist(2026)['drafts_dated_in_year']->value);

        $entry = $this->drafts()->post($draft);
        $entries = LedgerEntry::query()->count();
        app(YearClose::class)->close(2026);
        $this->assertSame(['2026-12-31', $entries], [app(Lock::class)->closedThrough(), LedgerEntry::query()->count()]);
        $this->assertSame([], app(LedgerCheck::class)->run());
        $this->assertTrue(app(TrialBalance::class)->on('2027-01-01')->balances());

        // Closing past the second date needs nothing either, and an old window is still answered with the pair.
        $this->stepOn('2027-02-02');
        app(Lock::class)->close('2027-01-31');
        $this->assertSame([$entry->id, $entry->reversedBy->id], [($again = $this->drafts()->post($draft))->id, $again->reversedBy->id]);
        $this->assertSame([], app(LedgerCheck::class)->run());
    }

    public function test_a_month_closes_between_the_two_dates_of_a_posted_pair(): void
    {
        $this->drafts()->post($this->draft('2026-12-01', '2026-11-30'));
        app(Lock::class)->close('2026-11-30');

        $this->assertSame('2026-11-30', app(Lock::class)->closedThrough());
        $this->assertSame([], app(LedgerCheck::class)->run());
    }

    public function test_an_account_retired_before_the_second_date_does_not_undo_the_pair(): void
    {
        $this->drafts()->post($this->draft());
        $this->stepOn('2027-01-02');
        app(ChartOfAccounts::class)->retire($this->accountIds['2300']);

        $this->assertSame([], app(LedgerCheck::class)->run());
    }

    public function test_the_ledger_check_names_a_reversal_that_is_missing_or_on_another_day(): void
    {
        $draft = $this->draft();
        $wrong = $this->draft('2026-12-31');
        $entry = $this->drafts()->post($draft);
        $faults = static fn (): array => array_map(static fn ($fault): array => [$fault->code, $fault->sentence], app(LedgerCheck::class)->run());
        $this->assertSame([], $faults(), 'a draft that is not posted may be wrong');

        DB::table('journal_drafts')->where('id', $draft->id)->update(['reverse_on' => '2027-01-02']);
        $this->assertSame([[LedgerCheck::REVERSAL_MISSING, 'J-0001 was posted to be reversed on 2027-01-02, but J-0002, which reverses it, is dated 2027-01-01.']], $faults());

        $alone = $this->drafts()->post($this->draft(null));
        DB::table('journal_drafts')->where('id', $draft->id)->update(['reverse_on' => '2027-01-01']);
        DB::table('journal_drafts')->where('posted_entry_id', $alone->id)->update(['reverse_on' => '2027-01-01']);
        $this->assertSame([[LedgerCheck::REVERSAL_MISSING, 'J-0003 was posted to be reversed on 2027-01-01, but no entry reverses it.']], $faults());
        $this->assertSame([null, 'J-0002'], [$wrong->fresh()->posted_entry_id, $entry->reversedBy->number]);
    }
}
