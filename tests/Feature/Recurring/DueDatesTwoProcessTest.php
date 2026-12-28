<?php

namespace Tests\Feature\Recurring;

use App\Bills\BillVoids;
use App\Ledger\Reasons;
use App\Models\InvoiceDraft;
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
    }

    public function test_an_expense_voided_while_it_is_linked_is_not_linked(): void
    {
        $schedule = $this->makeSchedule('expense');
        $expense = $this->recordExpense($this->expenseForm(['amount_minor' => 12000]), 'the one');
        $this->begin(fn () => $this->voidOf($expense));
        $this->assertTheSecondWriterWasRefused([Reasons::LINK_DOES_NOT_FIT], $this->answerAfterCommitting(self::order('link_date', $schedule, ['expense' => $expense->id])), 'a link behind a void');
        $this->assertSame(0, ScheduleOccurrence::query()->count());
    }

    public function test_a_date_made_while_its_schedule_is_changed_is_refused(): void
    {
        $schedule = $this->makeSchedule();
        $this->begin(fn () => app(Schedules::class)->change($schedule, 1, $this->scheduleForm('bill', [], [['6010', 90000]])));
        $this->assertTheSecondWriterWasRefused([Reasons::SCHEDULE_CHANGED_ELSEWHERE], $this->answerAfterCommitting(self::order('make_date', $schedule)), 'a make behind a change');
        $this->assertSame(0, VendorBill::query()->count());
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
    }
}
