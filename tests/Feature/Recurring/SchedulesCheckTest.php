<?php

namespace Tests\Feature\Recurring;

use App\Invoicing\InvoiceDrafts;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Recurring\DueDates;
use App\Recurring\Schedules;
use App\Recurring\SchedulesCheck;
use Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesSchedules;
use Tests\TestCase;

/**
 * The schedules' part of anvil:documents:check (App\Recurring\SchedulesCheck):
 * silent with no schedule, whole after every kind of answer and after a change,
 * and each fault named, put in as the app never writes it.
 */
class SchedulesCheckTest extends TestCase
{
    use MakesSchedules;
    use RunsOnEngines;

    private const DUE = '2027-05-05';

    private Schedule $rent;

    private Schedule $tuningEachMonth;

    private function begin(): void
    {
        $this->startScheduleBooks();
        $this->rent = $this->makeSchedule('bill', ['first_date' => '2027-04-05']);
        $this->tuningEachMonth = $this->makeSchedule('invoice');
        $dates = app(DueDates::class);
        $dates->skip($this->rent, '2027-04-05', 1);
        $this->voidBill($dates->make($this->rent, self::DUE, 1)->document);
        $dates->make($this->rent, self::DUE, 2);
        app(InvoiceDrafts::class)->discard($dates->make($this->tuningEachMonth, self::DUE, 1)->document);
    }

    public function test_with_no_schedule_it_says_nothing(): void
    {
        $this->startScheduleBooks();
        $this->assertStringNotContainsString('schedule', $this->assertTheBooksCheck());
        $this->assertFalse(app(SchedulesCheck::class)->covers());
    }

    public function test_every_kind_of_answer_is_whole_also_after_the_schedule_is_changed(): void
    {
        $this->begin();
        $pass = 'PASS: 2 schedules and 4 answered dates checked; every answer names a document that is there, or a draft that was discarded, and no date and no document is answered twice over.';
        $this->assertStringContainsString($pass, $this->assertTheBooksCheck());

        app(Schedules::class)->change($this->rent, 1, $this->scheduleForm('bill', ['contact_id' => $this->vendor()->id, 'first_date' => '2027-06-20'], [['6060', 100]]));
        $this->assertStringContainsString($pass, $this->assertTheBooksCheck(), 'another vendor, amount, account and first date');
    }

    /** @return array<string, array{Closure(self): void, string, string}> what is put in, the fault, a part of its sentence */
    public static function faults(): array
    {
        return [
            'a bill that is not there' => [static fn (self $test) => $test->answer($test->makeSchedule('bill', ['name' => 'Rent too']), self::DUE, 'made', 'vendor_bill', 999), SchedulesCheck::DOCUMENT_MISSING, '2027-05-05 of Rent too, attempt 1 names Bill 999, which is not there.'],
            'a draft that no one discarded' => [static fn (self $test) => $test->answer($test->tuningEachMonth, self::DUE, 'made', 'invoice_draft', 999, 2), SchedulesCheck::DOCUMENT_MISSING, 'the history does not say that it was discarded'],
            'another kind of document' => [static fn (self $test) => $test->answer($test->tuningEachMonth, self::DUE, 'made', 'vendor_bill', 1, 2), SchedulesCheck::ANSWER_DIFFERS, 'is answered "made" and names vendor_bill'],
            'a link on an invoice' => [static fn (self $test) => $test->answer($test->tuningEachMonth, self::DUE, 'linked', 'expense', 1, 2), SchedulesCheck::ANSWER_DIFFERS, 'is answered "linked" and names expense'],
            'an attempt left out' => [static fn (self $test) => $test->answer($test->tuningEachMonth, self::DUE, 'skipped', null, null, 3), SchedulesCheck::ATTEMPTS_DIFFER, 'attempt 3 is not the next one'],
            'an answer after one that stands' => [static fn (self $test) => $test->answer($test->rent, '2027-04-05', 'skipped', null, null, 2), SchedulesCheck::ATTEMPTS_DIFFER, '2027-04-05 of Rent, attempt 1 still stands'],
            'one bill for two dates' => [static fn (self $test) => $test->answer($test->makeSchedule('bill', ['name' => 'Rent too']), self::DUE, 'made', 'vendor_bill', (int) DB::table('vendor_bills')->max('id')), SchedulesCheck::ANSWERED_TWICE, 'answers more than one date: 2027-05-05 of Rent, attempt 2; 2027-05-05 of Rent too, attempt 1.'],
        ];
    }

    /** @param  Closure(self): void  $put */
    #[DataProvider('faults')]
    public function test_each_fault_is_named(Closure $put, string $code, string $sentence): void
    {
        $this->begin();
        $put($this);
        $faults = app(SchedulesCheck::class)->run();

        $this->assertSame([$code], array_column($faults, 'code'));
        $this->assertStringContainsString($sentence, $faults[0]->sentence);
        [$exit, $output] = $this->artisanRun('anvil:documents:check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString("FAULT ({$code}): {$faults[0]->sentence}", $output);
        $this->assertStringContainsString('FAIL: 1 fault in ', $output);
        $this->assertSame(0, ScheduleOccurrence::query()->where('attempt', 0)->count());
    }
}
