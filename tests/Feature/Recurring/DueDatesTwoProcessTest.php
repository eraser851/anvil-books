<?php

namespace Tests\Feature\Recurring;

use App\Bills\BillVoids;
use App\Invoicing\InvoiceDrafts;
use App\Journal\JournalDrafts;
use App\Ledger\Reasons;
use App\Models\Expense;
use App\Models\InvoiceDraft;
use App\Models\JournalDraft;
use App\Models\JournalDraftLine;
use App\Models\LedgerEntry;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;
use App\Recurring\DueDates;
use App\Recurring\Schedules;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesSchedules;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * Two people answering a schedule's date at once, each a process of its own
 * (StartsASecondWriter). The second waits for the schedule's row, or for the
 * expense both would link, and then sees what the first did. They need MySQL or
 * MariaDB; SQLite lets one writer in at a time.
 */
class DueDatesTwoProcessTest extends TestCase
{
    use MakesSchedules;
    use RunsOnEngines;
    use StartsASecondWriter;

    private const DUE = '2027-05-05';

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireMysqlFamily();
        $this->startScheduleBooks();
    }

    private function dates(): DueDates
    {
        return app(DueDates::class);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    private function begin(Closure $write): mixed
    {
        DB::beginTransaction();

        return $write();
    }

    /** @return array<string, mixed> */
    private static function order(string $do, Schedule $schedule, array $more = []): array
    {
        return $more + ['do' => $do, 'schedule' => $schedule->id, 'due' => self::DUE, 'attempt' => 1];
    }

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return ['a bill' => ['bill'], 'an expense' => ['expense'], 'an invoice' => ['invoice'], 'a journal entry' => ['journal']];
    }

    #[DataProvider('kinds')]
    public function test_the_same_date_made_in_two_windows_is_one_document(string $kind): void
    {
        $schedule = $this->makeSchedule($kind);
        $first = $this->begin(fn () => $this->dates()->make($schedule, self::DUE, 1));
        $second = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(self::order('make_date', $schedule)), 'the same date');

        $this->assertSame(['id' => $first->document->id, 'occurrence' => $first->occurrence->id, 'created' => false], $second);
        $this->assertSame(1, ScheduleOccurrence::query()->count());
        $this->assertTheBooksCheck();
    }

    public function test_a_date_made_and_skipped_at_once_has_the_first_answer(): void
    {
        $schedule = $this->makeSchedule();
        $this->begin(fn () => $this->dates()->make($schedule, self::DUE, 1));
        $this->assertTheSecondWriterWasRefused([Reasons::DATE_ANSWERED], $this->answerAfterCommitting(self::order('skip_date', $schedule)), 'a skip behind a make');

        $other = $this->makeSchedule('bill', ['name' => 'Another']);
        $this->begin(fn () => $this->dates()->skip($other, self::DUE, 1));
        $this->assertTheSecondWriterWasRefused([Reasons::DATE_ANSWERED], $this->answerAfterCommitting(self::order('make_date', $other)), 'a make behind a skip');

        $this->assertSame([1, 2], [VendorBill::query()->count(), ScheduleOccurrence::query()->count()]);
        $this->assertTheBooksCheck();
    }

    public function test_one_expense_linked_to_two_dates_at_once_is_the_firsts(): void
    {
        [$one, $two] = [$this->makeSchedule('expense'), $this->makeSchedule('expense', ['name' => 'Hosting too'])];
        $expense = $this->recordExpense($this->expenseForm(['amount_minor' => 12000]), 'the one');
        $this->begin(fn () => $this->dates()->link($one, self::DUE, 1, $expense));
        $this->assertTheSecondWriterWasRefused([Reasons::LINK_EXPENSE_NAMED], $this->answerAfterCommitting(self::order('link_date', $two, ['expense' => $expense->id])), 'a link behind a link');
        $this->assertSame(1, ScheduleOccurrence::query()->count());
        $this->assertTheBooksCheck();
    }

    public function test_an_expense_voided_while_it_is_linked_is_not_linked(): void
    {
        $schedule = $this->makeSchedule('expense');
        $expense = $this->recordExpense($this->expenseForm(['amount_minor' => 12000]), 'the one');
        $this->begin(fn () => $this->voidOf($expense));
        $this->assertTheSecondWriterWasRefused([Reasons::LINK_DOES_NOT_FIT], $this->answerAfterCommitting(self::order('link_date', $schedule, ['expense' => $expense->id])), 'a link behind a void');
        $this->assertSame(0, ScheduleOccurrence::query()->count());
        $this->assertTheBooksCheck();
    }

    public function test_a_date_made_while_its_schedule_is_changed_is_refused(): void
    {
        $schedule = $this->makeSchedule();
        $this->begin(fn () => app(Schedules::class)->change($schedule, 1, $this->scheduleForm('bill', [], [['6010', 90000]])));
        $this->assertTheSecondWriterWasRefused([Reasons::SCHEDULE_CHANGED_ELSEWHERE], $this->answerAfterCommitting(self::order('make_date', $schedule)), 'a make behind a change');
        $this->assertSame(0, VendorBill::query()->count());
        $this->assertTheBooksCheck();
    }

    public function test_a_date_made_while_its_schedule_is_retired_is_refused_and_the_other_way_about_it_is_kept(): void
    {
        $schedule = $this->makeSchedule();
        $this->begin(fn () => app(Schedules::class)->retire($schedule, 1));
        $this->assertTheSecondWriterWasRefused([Reasons::SCHEDULE_CHANGED_ELSEWHERE], $this->answerAfterCommitting(self::order('make_date', $schedule)), 'a make behind a retire');
        $this->assertSame([0, 0], [VendorBill::query()->count(), ScheduleOccurrence::query()->count()]);

        $other = $this->makeSchedule('bill', ['name' => 'Another']);
        $this->begin(fn () => $this->dates()->make($other, self::DUE, 1));
        $retired = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(['do' => 'retire_schedule', 'schedule' => $other->id, 'version' => 1]), 'a retire behind a make');
        $this->assertSame([2, 1, 1], [$retired['version'], VendorBill::query()->count(), ScheduleOccurrence::query()->count()]);
        $this->assertTheBooksCheck();
    }

    public function test_a_date_skipped_and_linked_at_once_has_the_first_answer(): void
    {
        $expense = $this->recordExpense($this->expenseForm(['amount_minor' => 12000]), 'the one');
        $schedule = $this->makeSchedule('expense');
        $this->begin(fn () => $this->dates()->skip($schedule, self::DUE, 1));
        $this->assertTheSecondWriterWasRefused([Reasons::DATE_ANSWERED], $this->answerAfterCommitting(self::order('link_date', $schedule, ['expense' => $expense->id])), 'a link behind a skip');

        $other = $this->makeSchedule('expense', ['name' => 'Hosting too']);
        $this->begin(fn () => $this->dates()->link($other, self::DUE, 1, $expense));
        $this->assertTheSecondWriterWasRefused([Reasons::DATE_ANSWERED], $this->answerAfterCommitting(self::order('skip_date', $other)), 'a skip behind a link');

        $this->assertSame([ScheduleOccurrence::SKIPPED, ScheduleOccurrence::LINKED], ScheduleOccurrence::query()->orderBy('id')->pluck('answer')->all());
        $this->assertTheBooksCheck();
    }

    public function test_a_date_made_and_linked_at_once_has_the_first_answer(): void
    {
        $expense = $this->recordExpense($this->expenseForm(['amount_minor' => 12000]), 'the one');
        $schedule = $this->makeSchedule('expense');
        $this->begin(fn () => $this->dates()->make($schedule, self::DUE, 1));
        $this->assertTheSecondWriterWasRefused([Reasons::DATE_ANSWERED], $this->answerAfterCommitting(self::order('link_date', $schedule, ['expense' => $expense->id])), 'a link behind a make');

        $other = $this->makeSchedule('expense', ['name' => 'Hosting too']);
        $this->begin(fn () => $this->dates()->link($other, self::DUE, 1, $expense));
        $this->assertTheSecondWriterWasRefused([Reasons::DATE_ANSWERED], $this->answerAfterCommitting(self::order('make_date', $other)), 'a make behind a link');

        $this->assertSame([ScheduleOccurrence::MADE, ScheduleOccurrence::LINKED], ScheduleOccurrence::query()->orderBy('id')->pluck('answer')->all());
        $this->assertSame(2, Expense::query()->count());
        $this->assertTheBooksCheck();
    }

    public function test_a_schedules_draft_posted_from_two_windows_is_one_pair_and_only_as_it_was_shown(): void
    {
        $draft = $this->dates()->make($this->makeSchedule('journal'), self::DUE, 1)->document;
        $this->assertInstanceOf(JournalDraft::class, $draft);
        $drafts = app(JournalDrafts::class);
        $lines = $draft->lines()->get()->map(static fn (JournalDraftLine $line): array => $line->only(['account_id', 'amount_minor', 'contact_id', 'memo']))->all();
        $drafts->update($draft, 1, self::DUE, 'Insurance used', $lines, '2027-06-01');

        $entries = LedgerEntry::query()->count();

        // "Post both" behind a save: what it showed is not what is there.
        $this->begin(fn () => $drafts->update($draft, 2, self::DUE, 'Insurance used', $lines, '2027-07-01'));
        $this->assertTheSecondWriterWasRefused([Reasons::DRAFT_CHANGED_ELSEWHERE], $this->answerAfterCommitting(['do' => 'post_draft', 'draft' => $draft->id, 'version' => 2]), 'a post behind a save');
        $this->assertSame($entries, LedgerEntry::query()->count());

        // Twice at once: the second gets the first's pair.
        $first = $this->begin(fn () => $drafts->post($draft->id, 3));
        $second = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(['do' => 'post_draft', 'draft' => $draft->id, 'version' => 3]), 'a post behind a post');
        $this->assertSame([$first->id, $first->reversedBy->number, false], [$second['id'], $second['reversed_by'], $second['created']]);
        $this->assertSame($entries + 2, LedgerEntry::query()->count());

        // And a save behind a post.
        $other = $this->dates()->make($this->makeSchedule('journal', ['name' => 'Another']), self::DUE, 1)->document;
        $this->begin(fn () => $drafts->post($other->id, 1));
        $this->assertTheSecondWriterWasRefused([Reasons::DRAFT_POSTED], $this->answerAfterCommitting(['do' => 'save_draft', 'draft' => $other->id, 'version' => 1, 'date' => self::DUE, 'memo' => 'Late', 'lines' => $lines]), 'a save behind a post');

        $this->assertSame([], $this->due());
        $this->assertTheBooksCheck();
    }

    /** @return array<string, array{string}> */
    public static function drafts(): array
    {
        return ['an invoice' => ['invoice'], 'a journal entry' => ['journal']];
    }

    /**
     * A make asks first and locks after, so it does not wait for a discard that
     * is not finished: it finds the date answered by the draft that is still
     * there. Once the discard is finished the date is due again, and two
     * windows make it once.
     */
    #[DataProvider('drafts')]
    public function test_a_draft_discarded_while_its_date_is_made_again_is_made_again_once(string $kind): void
    {
        $schedule = $this->makeSchedule($kind);
        $drafts = static fn (): int => $kind === 'invoice' ? InvoiceDraft::query()->count() : JournalDraft::query()->count();
        $before = $drafts();
        $draft = $this->dates()->make($schedule, self::DUE, 1)->document;

        $this->begin(fn () => $kind === 'invoice' ? app(InvoiceDrafts::class)->discard($draft->id) : app(JournalDrafts::class)->discard($draft->id));
        $again = ['attempt' => 2] + self::order('make_date', $schedule);
        $early = $this->theSecondWritersAnswer($this->startTheSecondWriter($again));
        DB::commit();
        $this->assertSame([Reasons::DATE_ANSWERED], $early['refused'] ?? null, (string) json_encode($early));
        $this->assertSame([[$schedule->name, self::DUE, 2]], $this->due());

        $first = $this->begin(fn () => $this->dates()->make($schedule, self::DUE, 2));
        $second = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting($again), 'the date made again in two windows');
        $this->assertSame([$first->document->id, false], [$second['id'], $second['created']]);
        $this->assertSame([1, 2], ScheduleOccurrence::query()->orderBy('attempt')->pluck('attempt')->all());
        $this->assertSame($before + 1, $drafts());
        $this->assertSame([], $this->due());
        $this->assertTheBooksCheck();
    }

    public function test_a_copy_recorded_while_the_date_is_made_again_leaves_the_date_to_the_first(): void
    {
        $schedule = $this->makeSchedule();
        $bill = $this->dates()->make($schedule, self::DUE, 1)->document;
        $this->voidBill($bill);
        $form = app(BillVoids::class)->copyForm($bill);
        $again = $this->begin(fn () => $this->dates()->make($schedule, self::DUE, 2))->document;
        $copy = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(['do' => 'record_bill', 'fields' => $form, 'key' => md5('the copy')]), 'a copy behind a make');

        $this->assertTrue($copy['created']);
        $this->assertSame([$bill->id, $again->id], ScheduleOccurrence::query()->orderBy('attempt')->pluck('document_id')->all());
        $this->assertTheBooksCheck();
    }

    public function test_two_dates_of_two_schedules_for_one_customer_do_not_stop_each_other(): void
    {
        [$one, $two] = [$this->makeSchedule('invoice'), $this->makeSchedule('invoice', ['name' => 'Another'])];
        $this->begin(fn () => $this->dates()->make($one, self::DUE, 1));
        $second = $this->assertTheSecondWriterWentThrough($this->answerAfterCommitting(self::order('make_date', $two)), 'the customer is waited for');
        $this->assertTrue($second['created']);
        $this->assertSame(2, InvoiceDraft::query()->count());
        $this->assertTheBooksCheck();
    }
}
