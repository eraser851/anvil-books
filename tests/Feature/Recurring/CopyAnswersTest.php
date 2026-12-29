<?php

namespace Tests\Feature\Recurring;

use App\Bills\BillVoids;
use App\Expenses\ExpenseVoids;
use App\Invoicing\DocumentVoids;
use App\Invoicing\InvoiceDrafts;
use App\Invoicing\Invoices;
use App\Invoicing\InvoicingSettings;
use App\Ledger\Reasons;
use App\Ledger\Refused;
use App\Models\Expense;
use App\Models\InvoiceDraft;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;
use App\Recurring\DueDates;
use App\Recurring\Schedules;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesSchedules;
use Tests\Support\ShowsLocksInQueries;
use Tests\TestCase;

/**
 * "Void and copy" of a document that answers a schedule's date
 * (App\Recurring\CopyAnswers): the copy answers the date, as its next attempt.
 */
class CopyAnswersTest extends TestCase
{
    use MakesSchedules;
    use RunsOnEngines;
    use ShowsLocksInQueries;

    private const DUE = '2027-05-05';

    protected function setUp(): void
    {
        parent::setUp();
        $this->startScheduleBooks();
    }

    private function dates(): DueDates
    {
        return app(DueDates::class);
    }

    /** The bill is voided and its copy's form filled in, as the page does it. @return array<string, mixed> */
    private function voidedForACopy(VendorBill $bill): array
    {
        $this->voidBill($bill);

        return app(BillVoids::class)->copyForm($bill);
    }

    /** @return list<array{int, string, string|null, int|null}> every answer: attempt, answer, what it names */
    private function answers(): array
    {
        return ScheduleOccurrence::query()->orderBy('id')->get()->map(static fn (ScheduleOccurrence $row): array => [$row->attempt, $row->answer, $row->document_type, $row->document_id])->all();
    }

    public function test_a_bills_copy_answers_its_date_as_the_next_attempt(): void
    {
        $bill = $this->dates()->make($this->makeSchedule(), self::DUE, 1)->document;
        $form = ['total_minor' => 90000, 'lines' => [['account_id' => $this->accountId('6010'), 'amount_minor' => 90000]]] + $this->voidedForACopy($bill);
        $this->assertSame([['Rent', self::DUE, 2]], $this->due(), 'until the copy is recorded the date is due');

        $copy = $this->recordBill($form, 'the copy');
        $this->assertSame([], $this->due());
        $this->assertSame([[1, 'made', 'vendor_bill', $bill->id], [2, 'made', 'vendor_bill', $copy->id]], $this->answers());
        $this->assertSame($copy->id, $this->recordBill($form, 'the copy')->id);
        $this->assertCount(2, $this->answers(), 'the same form again');

        // And a copy of the copy.
        $third = $this->recordBill($this->voidedForACopy($copy), 'the third');
        $this->assertSame([3, 'made', 'vendor_bill', $third->id], $this->answers()[2]);
        $this->assertTheBooksCheck();
    }

    public function test_an_expenses_copy_answers_made_as_made_and_linked_as_linked(): void
    {
        $made = $this->dates()->make($this->makeSchedule('expense'), self::DUE, 1)->document;
        $linked = $this->recordExpense($this->expenseForm(['amount_minor' => 85000, 'contact_id' => $this->vendor('Cedar Lane Properties')->id]), 'paid at once');
        $this->dates()->link($this->makeSchedule(), self::DUE, 1, $linked);
        $copies = [];

        foreach ([$made, $linked] as $expense) {
            $this->voidOf($expense);
            $copies[] = $this->recordExpense(['amount_minor' => 100, 'lines' => [['account_id' => $this->accountId('6060'), 'amount_minor' => 100]]] + app(ExpenseVoids::class)->copyForm($expense), "copy of {$expense->id}");
        }

        $this->assertSame([], $this->due());
        $this->assertSame([[2, 'made', 'expense', $copies[0]->id], [2, 'linked', 'expense', $copies[1]->id]], array_slice($this->answers(), 2));
        $this->assertTheBooksCheck();
    }

    public function test_an_invoices_copy_is_a_draft_that_answers_its_date(): void
    {
        app(InvoicingSettings::class)->change(['terms_days' => 30, 'note' => null, 'start_date' => '2027-02-01']);
        $draft = $this->dates()->make($this->makeSchedule('invoice'), self::DUE, 1)->document;
        $invoice = app(Invoices::class)->issue($draft);
        $copy = fn () => app(DocumentVoids::class)->voidAndCopy($invoice, '2027-05-10', 'Wrong lines', md5('void and copy'));
        $made = $copy()->draft;

        $this->assertSame([], $this->due());
        $this->assertSame([[1, 'made', 'invoice_draft', $draft->id], [2, 'made', 'invoice_draft', $made->id]], $this->answers());
        $this->assertSame([$made->id, 2], [$copy()->draft->id, count($this->answers())], 'the same form again');
        app(InvoiceDrafts::class)->discard($made);
        $this->assertSame([['Monthly tuning', self::DUE, 3]], $this->due());
        $this->assertTheBooksCheck();
    }

    /** R284: a "Void and copy" sent late made a draft beside the date's new answer, whichever that was. */
    public function test_a_void_and_copy_sent_late_makes_nothing_beside_the_dates_new_answer(): void
    {
        app(InvoicingSettings::class)->change(['terms_days' => 30, 'note' => null, 'start_date' => '2027-02-01']);
        $late = function (int $invoice, string $key): void {
            $before = $this->rowsWritten();

            try {
                app(DocumentVoids::class)->voidAndCopy($invoice, '2027-05-10', 'Wrong lines', md5($key));
                $this->fail('It was not refused.');
            } catch (Refused $refused) {
                $this->assertSame([Reasons::ALREADY_VOID], $refused->reasons());
            }

            $this->assertSame($before, $this->rowsWritten());
        };

        // After a plain void: while the date is due again, and once it is made again.
        $schedule = $this->makeSchedule('invoice');
        $first = app(Invoices::class)->issue($this->dates()->make($schedule, self::DUE, 1)->document);
        app(DocumentVoids::class)->voidInvoice($first, '2027-05-10', 'Wrong lines', md5('plain'));
        $this->assertSame([['Monthly tuning', self::DUE, 2]], $this->due());
        $late($first->id, 'older window');
        $this->assertSame([['Monthly tuning', self::DUE, 2]], $this->due());
        $second = app(Invoices::class)->issue($this->dates()->make($schedule, self::DUE, 2)->document);
        $late($first->id, 'older window');

        // After "Void and copy" whose draft was discarded, and the date skipped.
        app(InvoiceDrafts::class)->discard(app(DocumentVoids::class)->voidAndCopy($second, '2027-05-10', 'Wrong lines', md5('copied'))->draft);
        $this->dates()->skip($schedule, self::DUE, 4);
        $late($second->id, 'copied');
        $this->assertSame([], $this->due());
        $this->assertSame(0, InvoiceDraft::query()->whereNull('issued_invoice_id')->count());
        $this->assertTheBooksCheck();
    }

    public function test_a_copy_of_what_no_schedule_made_answers_nothing(): void
    {
        $this->makeSchedule();
        $this->recordBill($this->voidedForACopy($this->recordBill($this->billForm(), 'by hand')), 'a copy');
        $this->assertSame([], $this->answers());
        $this->assertSame([['Rent', self::DUE, 1]], $this->due());
    }

    public function test_a_date_answered_another_way_since_keeps_that_answer_and_the_copy_is_recorded(): void
    {
        $schedule = $this->makeSchedule();
        $bill = $this->dates()->make($schedule, self::DUE, 1)->document;
        $form = $this->voidedForACopy($bill);
        $this->dates()->skip($schedule, self::DUE, 2);

        $this->assertSame($bill->id, $this->recordBill($form, 'late')->copied_from_vendor_bill_id);
        $this->assertCount(2, $this->answers());
        $this->assertTheBooksCheck();
    }

    public function test_a_retired_schedules_date_is_answered_and_one_it_no_longer_has_is_not(): void
    {
        [$retired, $moved, $later] = [$this->makeSchedule(), $this->makeSchedule('bill', ['name' => 'Moved']), $this->makeSchedule('bill', ['name' => 'Later'])];
        $forms = array_map(fn (Schedule $schedule): array => $this->voidedForACopy($this->dates()->make($schedule, self::DUE, 1)->document), [$retired, $moved, $later]);
        $change = fn (Schedule $schedule, string $first) => app(Schedules::class)->change($schedule, 1, $this->scheduleForm('bill', ['name' => $schedule->name, 'first_date' => $first]));
        app(Schedules::class)->retire($retired, 1);
        $change($moved, '2027-05-01');
        $change($later, '2027-06-01');

        foreach ($forms as $index => $form) {
            $this->recordBill($form, "copy {$index}");
        }

        $this->assertSame([[$retired->id, 1], [$moved->id, 1], [$later->id, 1], [$retired->id, 2], [$later->id, 2]], ScheduleOccurrence::query()->orderBy('id')->get()->map(static fn (ScheduleOccurrence $row): array => [$row->schedule_id, $row->attempt])->all());
        $this->assertSame([['Moved', '2027-05-01', 1]], $this->due());
        $this->assertTheBooksCheck();
    }

    public function test_the_copy_and_its_answer_are_written_together_or_not_at_all(): void
    {
        $form = $this->voidedForACopy($this->dates()->make($this->makeSchedule(), self::DUE, 1)->document);
        $before = $this->rowsWritten();
        ScheduleOccurrence::creating(static fn () => throw new RuntimeException('stopped'));

        try {
            $this->recordBill($form, 'the copy');
            $this->fail('The answer was not written.');
        } catch (RuntimeException $stopped) {
            $this->assertSame('stopped', $stopped->getMessage());
        } finally {
            ScheduleOccurrence::flushEventListeners();
        }

        $this->assertSame($before, $this->rowsWritten());
    }

    public function test_a_copy_holds_the_schedules_row_first(): void
    {
        app(InvoicingSettings::class)->change(['terms_days' => 30, 'note' => null, 'start_date' => '2027-02-01']);
        [$rent, $hosting, $tuning] = [$this->makeSchedule(), $this->makeSchedule('expense'), $this->makeSchedule('invoice')];
        $bill = $this->dates()->make($rent, self::DUE, 1)->document;
        $expense = $this->dates()->make($hosting, self::DUE, 1)->document;
        $invoice = app(Invoices::class)->issue($this->dates()->make($tuning, self::DUE, 1)->document);
        $billForm = $this->voidedForACopy($bill);
        $this->voidOf($expense);
        $expenseForm = app(ExpenseVoids::class)->copyForm($expense);
        $this->showLocksInQueries();
        $first = fn ($write, int $count): array => array_map(static fn (array $lock): array => array_slice($lock, 0, 2), array_slice($this->locksOf($write), 0, $count));

        $this->assertSame([['schedules', $rent->id], ['contacts', $rent->contact_id], ['vendor_bills', $bill->id], ['sequences', 'journal']], $first(fn () => $this->recordBill($billForm, 'one'), 4));
        $this->assertSame([['schedules', $hosting->id], ['contacts', $hosting->contact_id], ['expenses', $expense->id], ['sequences', 'journal']], $first(fn () => $this->recordExpense($expenseForm, 'two'), 4));
        $this->assertSame([['schedules', $tuning->id], ['contacts', $tuning->contact_id], ['invoices', $invoice->id], ['sequences', 'journal']], $first(fn () => app(DocumentVoids::class)->voidAndCopy($invoice, '2027-05-10', 'Wrong', md5('three')), 4));
        $this->assertSame([2, 2, 2], [VendorBill::query()->count(), Expense::query()->count(), InvoiceDraft::query()->count()]);
        $this->assertSame(6, DB::table('schedule_occurrences')->count());
    }
}
