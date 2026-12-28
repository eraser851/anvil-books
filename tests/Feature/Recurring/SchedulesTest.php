<?php

namespace Tests\Feature\Recurring;

use App\Bills\Bills;
use App\Contacts\Contacts;
use App\History\Action;
use App\Invoicing\Items;
use App\Invoicing\RequestKeys;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Reasons;
use App\Models\HistoryEntry;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Recurring\Schedules;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesSchedules;
use Tests\Support\ShowsLocksInQueries;
use Tests\Support\StartsASecondWriter;
use Tests\TestCase;

/**
 * Schedules made, changed and retired (App\Recurring\Schedules), on small
 * books: what is kept, every refusal with its reason and nothing written, the
 * versions and the history, what a change may do to dates already answered, and
 * the order of the locks. What is due is DueListTest's.
 */
class SchedulesTest extends TestCase
{
    use MakesSchedules;
    use RunsOnEngines;
    use ShowsLocksInQueries;
    use StartsASecondWriter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startScheduleBooks();
    }

    private function schedules(): Schedules
    {
        return app(Schedules::class);
    }

    /** @return array<string, mixed> the schedule as its history has it, read afresh */
    private function kept(Schedule $schedule): array
    {
        return Schedules::describe(Schedule::query()->findOrFail($schedule->id));
    }

    public function test_a_schedule_of_each_kind_is_kept_as_its_form_gave_it(): void
    {
        $line = ['item_id' => null, 'account_id' => null, 'contact_id' => null, 'description' => null, 'quantity' => null, 'unit_price_minor' => null, 'amount_minor' => null, 'taxable' => false, 'memo' => null];
        $head = ['every' => 1, 'unit' => 'month', 'first_date' => '2027-05-05', 'last_date' => null, 'times' => null, 'memo' => null, 'account_id' => null, 'method' => null, 'version' => 1];

        $this->assertEquals(['kind' => 'bill', 'name' => 'Rent', 'contact_id' => $this->vendor('Cedar Lane Properties')->id, 'last_date' => '2028-05-04', 'memo' => 'Workshop', 'lines' => [
            ['account_id' => $this->accountId('6010'), 'amount_minor' => 85000, 'memo' => 'Workshop rent'] + $line,
        ]] + $head, $this->kept($this->makeSchedule('bill', ['name' => '  Rent ', 'last_date' => '2028-05-04', 'memo' => ' Workshop '])));

        $this->assertEquals(['kind' => 'expense', 'name' => 'Draw', 'contact_id' => null, 'every' => 2, 'unit' => 'week', 'account_id' => $this->accountId('1020'), 'method' => 'bank_transfer', 'lines' => [
            ['account_id' => $this->accountId('3020')] + $line,
        ]] + $head, $this->kept($this->makeSchedule('expense', ['name' => 'Draw', 'contact_id' => null, 'every' => '2', 'unit' => 'week', 'account_id' => $this->accountId('1020'), 'method' => 'bank_transfer', 'amount_minor' => null], [['3020', null]])));

        // A contact, a paying account or a method given with a journal entry is left out: the kind has none.
        $journal = $this->scheduleForm('journal', ['times' => 12, 'contact_id' => $this->vendor()->id, 'account_id' => $this->accountId('1010'), 'method' => 'check']);
        $journal['lines'][1]['contact_id'] = $this->vendor()->id;
        $this->assertEquals(['kind' => 'journal', 'name' => 'Insurance used', 'contact_id' => null, 'times' => 12, 'lines' => [
            ['account_id' => $this->accountId('6020'), 'amount_minor' => 5350] + $line,
            ['account_id' => $this->accountId('1300'), 'amount_minor' => -5350, 'contact_id' => $this->vendor()->id] + $line,
        ]] + $head, $this->kept($this->schedules()->create('journal', $journal)));

        // What an invoice's line leaves out comes from its item, and is the schedule's own from then on.
        $invoice = $this->makeSchedule('invoice');
        app(Items::class)->change($this->tuning, ['unit_price_minor' => 17500]);
        $this->assertEquals(['kind' => 'invoice', 'name' => 'Monthly tuning', 'contact_id' => $this->customer()->id, 'lines' => [
            ['item_id' => $this->tuning->id, 'account_id' => $this->accountId('4010'), 'description' => 'Piano tuning', 'quantity' => '1.0000', 'unit_price_minor' => 16500] + $line,
        ]] + $head, $this->kept($invoice));

        $this->assertSame([null, 1], [$invoice->retired_at, $invoice->created_by]);
    }

    public function test_making_one_writes_the_schedule_and_one_history_line_and_no_document(): void
    {
        $before = $this->rowsWritten();
        $made = $this->makeSchedule();
        $after = $this->rowsWritten();

        $this->assertSame(['activity_history', 'schedule_lines', 'schedules'], collect($after)->filter(static fn (mixed $rows, string $table): bool => $rows !== $before[$table])->keys()->sort()->values()->all());
        $line = HistoryEntry::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame([Action::SCHEDULE_CREATED, Action::SUBJECT_SCHEDULE, $made->id, null], [$line->action, $line->subject_type, $line->subject_id, $line->old_values]);
        $this->assertEquals($this->kept($made), $line->new_values);
    }

    public function test_one_form_makes_one_schedule(): void
    {
        $key = RequestKeys::asFormKey(md5('a form'));
        $first = $this->schedules()->create('bill', $this->scheduleForm(), $key);
        $before = $this->rowsWritten();

        $this->assertSame($first->id, $this->schedules()->create('bill', $this->scheduleForm(), $key)->id);
        $this->assertSame($before, $this->rowsWritten());
        $this->assertNotSame($first->id, $this->schedules()->create('bill', $this->scheduleForm(), RequestKeys::asFormKey(md5('another')))->id);
        $this->makeSchedule();
        $this->makeSchedule();
        $this->assertSame(4, Schedule::query()->count(), 'without a key each is its own');
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: list<string>, 3?: list<array{0: string|null, 1: int|null, 2?: string|null}>, 4?: string}> kind, fields, reasons, lines, the first sentence */
    public static function refused(): array
    {
        return [
            'no name' => ['bill', ['name' => ' '], [Reasons::NAME_REQUIRED], null, 'Give the schedule a name.'],
            'a long name' => ['bill', ['name' => str_repeat('a', 121)], [Reasons::TOO_LONG]],
            'every nothing' => ['bill', ['every' => 0], [Reasons::HOW_OFTEN_INVALID]],
            'every 100' => ['bill', ['every' => 100], [Reasons::HOW_OFTEN_INVALID]],
            'every so often' => ['bill', ['every' => 'often'], [Reasons::HOW_OFTEN_INVALID]],
            'by the day' => ['bill', ['unit' => 'day'], [Reasons::HOW_OFTEN_INVALID]],
            'no first date' => ['bill', ['first_date' => null], [Reasons::DATE_REQUIRED]],
            'a first date that is none' => ['bill', ['first_date' => '2027-02-30'], [Reasons::DATE_INVALID], null, 'The first date is not a date.'],
            'a first date before the books' => ['bill', ['first_date' => '2025-12-31'], [Reasons::BEFORE_BOOKS_START], null, 'The books start on January 1, 2026. Give a first date on or after that.'],
            'a last date that is none' => ['bill', ['last_date' => 'soon'], [Reasons::DATE_INVALID], null, 'The last date is not a date.'],
            'a last date before the first' => ['bill', ['last_date' => '2027-05-04'], [Reasons::LAST_DATE_BEFORE_FIRST], null, 'The last date, May 4, 2027, is before the first, May 5, 2027.'],
            'no times' => ['bill', ['times' => 0], [Reasons::TIMES_INVALID]],
            'a thousand times' => ['bill', ['times' => 1000], [Reasons::TIMES_INVALID]],
            'some times' => ['bill', ['times' => 'some'], [Reasons::TIMES_INVALID]],
            'two ends' => ['bill', ['times' => 3, 'last_date' => '2028-01-01'], [Reasons::LAST_DATE_AND_TIMES]],
            'a bill with no vendor' => ['bill', ['contact_id' => null], [Reasons::VENDOR_REQUIRED]],
            'a bill from nobody known' => ['bill', ['contact_id' => 99999], [Reasons::UNKNOWN_CONTACT]],
            'a bill with no line' => ['bill', [], [Reasons::NO_LINES], []],
            'a bill on an account money is in' => ['bill', [], [Reasons::ACCOUNT_NOT_ALLOWED_ON_BILL], [['1010', 100]]],
            'a bill\'s line of zero' => ['bill', [], [Reasons::ZERO_LINE], [['6010', 0], ['6010', 100]]],
            'a bill below zero' => ['bill', [], [Reasons::AMOUNT_NOT_ABOVE_ZERO], [['6010', -100]]],
            'a long memo' => ['bill', ['memo' => str_repeat('a', 501)], [Reasons::TOO_LONG]],
            'a line\'s long memo' => ['bill', [], [Reasons::TOO_LONG], [['6010', 100, str_repeat('a', 256)]]],
            'a whole amount the lines are not' => ['bill', ['amount_minor' => 900], [Reasons::LINES_NOT_EQUAL_AMOUNT], [['6010', 1000]], 'The lines add up to $10.00 and the whole amount is $9.00.'],
            'a whole amount with a line left empty' => ['bill', ['amount_minor' => 900], [Reasons::LINES_NOT_EQUAL_AMOUNT], [['6010', 1000], ['6010', null]]],
            'a whole amount left empty, and lines that are not' => ['bill', ['amount_minor' => null], [Reasons::LINES_NOT_EQUAL_AMOUNT], [['6010', 1000]]],
            'an expense paid from no account' => ['expense', ['account_id' => null], [Reasons::ACCOUNT_NOT_MONEY]],
            'an expense paid some other way' => ['expense', ['method' => 'barter'], [Reasons::METHOD_INVALID]],
            'an expense on receivables' => ['expense', [], [Reasons::ACCOUNT_NOT_ALLOWED_ON_EXPENSE], [['1200', 100]]],
            'an entry of one line' => ['journal', [], [Reasons::FEWER_THAN_TWO_LINES], [['6020', 100]]],
            'an entry that does not balance' => ['journal', [], [Reasons::UNBALANCED], [['6020', 100], ['1300', -99]]],
            'an entry\'s line of zero' => ['journal', [], [Reasons::ZERO_AMOUNT], [['6020', 0], ['6020', 5], ['1300', -5]]],
            'an entry\'s line on no account' => ['journal', [], [Reasons::UNKNOWN_ACCOUNT], [[null, 5], ['1300', -5]]],
            'an entry\'s line on a retired account' => ['journal', [], [Reasons::RETIRED_ACCOUNT], [['6110', 5], ['1300', -5]]],
            'an entry\'s line too large' => ['journal', [], [Reasons::AMOUNT_TOO_LARGE, Reasons::AMOUNT_TOO_LARGE], [['6020', 100_000_000_000_000], ['1300', -100_000_000_000_000]]],
            'several at once' => ['bill', ['name' => '', 'every' => 0, 'contact_id' => null], [Reasons::NAME_REQUIRED, Reasons::HOW_OFTEN_INVALID, Reasons::VENDOR_REQUIRED]],
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<string>  $reasons
     * @param  list<array{0: string|null, 1: int|null, 2?: string|null}>|null  $lines
     */
    #[DataProvider('refused')]
    public function test_what_cannot_be_kept_is_refused_with_its_reason(string $kind, array $fields, array $reasons, ?array $lines = null, ?string $sentence = null): void
    {
        $refused = $this->assertRefusedFor($reasons, fn () => $this->makeSchedule($kind, $fields, $lines), $kind);

        if ($sentence !== null) {
            $this->assertStringStartsWith($sentence, $refused->getMessage());
        }

        // A change is asked the same.
        $schedule = $this->makeSchedule($kind);
        $this->assertRefusedFor($reasons, fn () => $this->schedules()->change($schedule, 1, $this->scheduleForm($kind, $fields, $lines)), "{$kind}, changed");
    }

    public function test_an_invoices_lines_and_customer_are_asked_by_the_drafts_rules(): void
    {
        $with = fn (array $line, array $fields = []): Closure => fn () => $this->makeSchedule('invoice', $fields + ['lines' => [$line + ['item_id' => $this->tuning->id, 'quantity' => '1']]]);

        $this->assertRefusedFor([Reasons::CUSTOMER_REQUIRED], $with([], ['contact_id' => null]));
        $this->assertRefusedFor([Reasons::NOT_A_CUSTOMER], $with([], ['contact_id' => $this->vendor()->id]));
        $this->assertRefusedFor([Reasons::NO_LINES], fn () => $this->makeSchedule('invoice', ['lines' => []]));
        $this->assertRefusedFor([Reasons::QUANTITY_INVALID], $with(['quantity' => 'one']));
        $this->assertRefusedFor([Reasons::UNKNOWN_ITEM], $with(['item_id' => 99999]));
        $this->assertRefusedFor([Reasons::QUANTITY_NOT_ABOVE_ZERO, Reasons::TOTAL_NOT_ABOVE_ZERO], $with(['quantity' => '-1']));
        $this->assertRefusedFor([Reasons::ZERO_LINE, Reasons::TOTAL_NOT_ABOVE_ZERO], $with(['unit_price_minor' => 0]));
        $this->assertRefusedFor([Reasons::ACCOUNT_NOT_INCOME], $with(['account_id' => $this->accountId('6010')]));

        // A quantity or a price left empty is asked for each time.
        $this->assertNull($with(['quantity' => null])()->lines->sole()->quantity);
        $this->assertNull($with(['unit_price_minor' => null])()->lines->sole()->unit_price_minor);
    }

    public function test_a_retired_contact_or_account_is_refused_but_a_journal_lines_contact_is_taken(): void
    {
        app(Contacts::class)->retire($this->vendor());
        app(ChartOfAccounts::class)->retire($this->accountId('6050'));

        $this->assertRefusedFor([Reasons::VENDOR_RETIRED], fn () => $this->makeSchedule('expense'));
        $this->assertRefusedFor([Reasons::RETIRED_ACCOUNT], fn () => $this->makeSchedule('bill', [], [['6050', 100]]));

        $form = $this->scheduleForm('journal');
        $form['lines'][0]['contact_id'] = $this->vendor()->id;
        $this->assertSame(1, $this->schedules()->create('journal', $form)->version, 'posting takes it, so a schedule does');
        $form['lines'][0]['contact_id'] = 99999;
        $this->assertRefusedFor([Reasons::UNKNOWN_CONTACT], fn () => $this->schedules()->create('journal', $form));
    }

    public function test_a_kind_that_is_none_is_a_fault_of_the_code(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->schedules()->create('transfer', $this->scheduleForm());
    }

    public function test_a_change_makes_the_next_version_with_one_history_line_and_leaves_the_answers(): void
    {
        $schedule = $this->makeSchedule('expense', [], [['6060', null]]);
        $this->answer($schedule, '2027-05-05', ScheduleOccurrence::SKIPPED);
        $answers = ScheduleOccurrence::query()->get()->toArray();
        $before = $this->kept($schedule);

        $changed = $this->schedules()->change($schedule->id, 1, $this->scheduleForm('expense', ['name' => 'The website'], [['6060', 20000], ['6050', 500]]));

        $this->assertSame([2, 'The website', [20000, 500], [1, 2]], [$changed->version, $changed->name, $changed->lines->pluck('amount_minor')->all(), $changed->lines->pluck('line_no')->all()]);
        $line = HistoryEntry::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame([Action::SCHEDULE_CHANGED, $schedule->id], [$line->action, $line->subject_id]);
        $this->assertEquals([$before, $this->kept($schedule)], [$line->old_values, $line->new_values]);
        $this->assertSame($answers, ScheduleOccurrence::query()->get()->toArray());
        $this->assertSame(1, HistoryEntry::query()->where('action', Action::SCHEDULE_CHANGED)->count());
    }

    public function test_a_form_sent_back_as_it_was_writes_nothing(): void
    {
        foreach (Schedule::KINDS as $kind) {
            $schedule = $this->makeSchedule($kind, ['memo' => 'As before', 'times' => 5]);
            $before = $this->rowsWritten();
            $this->assertSame(1, $this->schedules()->change($schedule->id, 1, $this->scheduleForm($kind, ['memo' => 'As before', 'times' => 5]))->version, $kind);
            $this->assertSame($before, $this->rowsWritten(), $kind);
        }
    }

    public function test_an_old_page_changes_and_retires_nothing(): void
    {
        $schedule = $this->makeSchedule();
        $this->schedules()->change($schedule, 1, $this->scheduleForm('bill', ['name' => 'Workshop']));

        $refused = $this->assertRefusedFor([Reasons::SCHEDULE_CHANGED_ELSEWHERE], fn () => $this->schedules()->change($schedule, 1, $this->scheduleForm('bill', ['name' => 'Old'])));
        $this->assertSame('This schedule was changed since you opened this page. Open it again to see it as it is now, then make your change.', $refused->getMessage());
        $this->assertRefusedFor([Reasons::SCHEDULE_CHANGED_ELSEWHERE], fn () => $this->schedules()->retire($schedule, 1));
        $this->assertRefusedFor([Reasons::SCHEDULE_CHANGED_ELSEWHERE], fn () => $this->schedules()->change($schedule, 3, $this->scheduleForm()), 'a version still to come');
    }

    public function test_retiring_makes_the_next_version_and_ends_it(): void
    {
        $schedule = $this->makeSchedule();
        $retired = $this->schedules()->retire($schedule, 1);

        $this->assertSame([2, '2027-05-10 12:00:00'], [$retired->version, $retired->retired_at?->format('Y-m-d H:i:s')]);
        $line = HistoryEntry::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame([Action::SCHEDULE_RETIRED, ['retired_at' => null, 'version' => 1], ['retired_at' => '2027-05-10 12:00:00', 'version' => 2]], [$line->action, $line->old_values, $line->new_values]);

        $before = $this->rowsWritten();
        $this->assertSame(2, $this->schedules()->retire($schedule, 1)->version, 'the same form again');
        $this->assertSame($before, $this->rowsWritten());
        $refused = $this->assertRefusedFor([Reasons::SCHEDULE_RETIRED], fn () => $this->schedules()->change($schedule, 2, $this->scheduleForm()));
        $this->assertSame('Rent is retired, so it does not change. Make a new schedule instead.', $refused->getMessage());
    }

    public function test_a_change_of_its_dates_may_not_leave_an_answered_one_out(): void
    {
        $schedule = $this->makeSchedule('bill', ['first_date' => '2027-01-01']);
        $change = fn (array $fields): Schedule => $this->schedules()->change($schedule->id, Schedule::query()->findOrFail($schedule->id)->version, $this->scheduleForm('bill', $fields + ['first_date' => '2027-01-01']));
        $this->answer($schedule, '2027-03-01', ScheduleOccurrence::SKIPPED);

        foreach (['another day' => ['first_date' => '2027-01-05'], 'by the week' => ['unit' => 'week', 'every' => 1], 'every third month from February' => ['first_date' => '2027-02-01', 'every' => 3]] as $what => $fields) {
            $refused = $this->assertRefusedFor([Reasons::ANSWERED_DATE_LEFT_OUT], fn () => $change($fields), $what);
            $this->assertSame('March 1, 2027 is answered already and would no longer be a date of this schedule, so the same time could be answered twice. Give a first date after March 1, 2027.', $refused->getMessage());
        }

        $this->assertSame(2, $change(['every' => 2])->version, 'March 1 is still one of them');
        $this->assertSame(3, $change(['first_date' => '2027-03-05'])->version, 'and here it is before them');
        $this->assertSame(4, $change(['first_date' => '2027-03-05', 'last_date' => '2027-03-05'])->version);
    }

    public function test_an_end_before_an_answered_date_and_an_answer_that_fell_do_not_stop_a_change(): void
    {
        $schedule = $this->makeSchedule('bill', ['first_date' => '2027-01-01']);
        $this->answer($schedule, '2027-03-01', ScheduleOccurrence::SKIPPED);
        $this->assertSame(2, $this->schedules()->change($schedule, 1, $this->scheduleForm('bill', ['first_date' => '2027-01-01', 'last_date' => '2027-02-01']))->version);

        // Its bill was voided, so nothing is answered.
        $other = $this->makeSchedule('bill', ['first_date' => '2027-05-05']);
        $bill = app(Bills::class)->record($this->billForm(), md5('a bill'));
        $this->answer($other, '2027-05-05', ScheduleOccurrence::MADE, 'vendor_bill', $bill->id);
        $later = $this->scheduleForm('bill', ['first_date' => '2027-05-04']);
        $this->assertRefusedFor([Reasons::ANSWERED_DATE_LEFT_OUT], fn () => $this->schedules()->change($other, 1, $later));
        $this->voidBill($bill);
        $this->assertSame(2, $this->schedules()->change($other, 1, $later)->version);
    }

    public function test_a_first_date_before_the_books_start_is_asked_about_only_when_it_is_changed(): void
    {
        $schedule = $this->makeSchedule();
        Schedule::query()->whereKey($schedule->id)->update(['first_date' => '2025-12-05']);

        $this->assertSame(2, $this->schedules()->change($schedule, 1, $this->scheduleForm('bill', ['first_date' => '2025-12-05', 'name' => 'Workshop']))->version);
        $this->assertRefusedFor([Reasons::BEFORE_BOOKS_START], fn () => $this->schedules()->change($schedule, 2, $this->scheduleForm('bill', ['first_date' => '2025-12-06'])));
    }

    public function test_an_item_a_schedule_names_is_not_deleted(): void
    {
        $this->makeSchedule('invoice');
        $refused = $this->assertRefusedFor([Reasons::ITEM_IN_USE], fn () => app(Items::class)->delete($this->tuning));
        $this->assertSame('Tuning is on a schedule, so it can\'t be deleted. Retire it instead.', $refused->getMessage());
    }

    public function test_the_schedules_row_is_asked_for_first(): void
    {
        $schedule = $this->makeSchedule('expense');
        $this->showLocksInQueries();

        $this->assertSame([['schedules', $schedule->id]], array_map(static fn (array $lock): array => [$lock[0], $lock[1]], array_slice($this->locksOf(fn () => $this->schedules()->change($schedule, 1, $this->scheduleForm('expense', ['name' => 'Other']))), 0, 1)));
        $this->assertSame(['schedules'], array_column($this->locksOf(fn () => $this->schedules()->retire($schedule, 2)), 0));
    }

    public function test_the_second_of_two_changes_at_one_moment_waits_and_is_refused(): void
    {
        $this->requireMysqlFamily();
        $schedule = $this->makeSchedule();

        $this->beginTheFirst(fn () => $this->schedules()->change($schedule, 1, $this->scheduleForm('bill', ['name' => 'The first'])));
        $answer = $this->answerAfterCommitting(['do' => 'change_schedule', 'schedule' => $schedule->id, 'version' => 1, 'fields' => $this->scheduleForm('bill', ['name' => 'The second'])]);

        $this->assertTheSecondWriterWasRefused([Reasons::SCHEDULE_CHANGED_ELSEWHERE], $answer, 'a change behind a change');
        $this->assertSame(['The first', 2], [Schedule::query()->findOrFail($schedule->id)->name, Schedule::query()->findOrFail($schedule->id)->version]);
    }

    public function test_one_form_sent_twice_at_one_moment_makes_one_schedule(): void
    {
        $this->requireMysqlFamily();
        $key = RequestKeys::asFormKey(md5('a form'));

        $first = $this->beginTheFirst(fn () => $this->schedules()->create('bill', $this->scheduleForm(), $key));
        $answer = $this->answerAfterCommitting(['do' => 'make_schedule', 'kind' => 'bill', 'fields' => $this->scheduleForm(), 'form_key' => $key]);

        $this->assertSame($first->id, $this->assertTheSecondWriterWentThrough($answer, 'the same form')['id']);
        $this->assertSame(1, Schedule::query()->count());
    }

    private function beginTheFirst(Closure $write): Schedule
    {
        DB::beginTransaction();

        return $write();
    }
}
