<?php

namespace Tests\Feature\Recurring;

use App\Ledger\Dates;
use App\Models\Schedule;
use App\Models\ScheduleOccurrence;
use App\Models\VendorBill;
use App\Recurring\DueDates;
use App\Recurring\DueList;
use Carbon\CarbonImmutable;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesSchedules;
use Tests\TestCase;

/**
 * Schedules first dated the 29th, the 30th and the 31st, and one by weeks,
 * looked at every day from December 2027 to March 2029, each date made on the
 * day it comes: February 29, 2028 and February 28, 2029 are the days of all
 * three, and the month after has its own day again (App\Recurring\ScheduleDates
 * works each from the first date; ScheduleDatesTest has the rule by itself).
 */
class MonthEndDatesTest extends TestCase
{
    use MakesSchedules;
    use RunsOnEngines;

    public function test_each_date_comes_due_on_its_day_and_is_made_with_it_through_two_februaries(): void
    {
        $this->startScheduleBooks();

        foreach (['29', '30', '31'] as $day) {
            $this->makeSchedule(Schedule::KIND_BILL, ['name' => "The {$day}", 'first_date' => "2027-12-{$day}"]);
        }

        $this->makeSchedule(Schedule::KIND_BILL, ['name' => 'Four weeks', 'first_date' => '2027-12-31', 'every' => 4, 'unit' => 'week']);

        for ($day = CarbonImmutable::parse('2027-12-01'); $day->format('Y-m-d') <= '2029-03-31'; $day = $day->addDay()) {
            $this->travelTo($day->setTime(12, 0));

            foreach (app(DueList::class)->on($day->format('Y-m-d')) as $line) {
                $this->assertSame([$day->format('Y-m-d'), 1], [$line->dueDate, $line->attempt], $line->schedule->name);
                $made = app(DueDates::class)->make($line->schedule, $line->dueDate, 1)->document;
                $this->assertInstanceOf(VendorBill::class, $made);
                $this->assertSame($line->dueDate, Dates::plain((string) $made->bill_date));
            }
        }

        $months = ['2027-12', '2028-01', '2028-02', '2028-03', '2028-04', '2028-05', '2028-06', '2028-07', '2028-08', '2028-09', '2028-10', '2028-11', '2028-12', '2029-01', '2029-02', '2029-03'];
        $days = static fn (array $of): array => array_map(static fn (string $month, int $day): string => sprintf('%s-%02d', $month, $day), $months, $of);
        $dates = static fn (string $name): array => ScheduleOccurrence::query()->where('schedule_id', Schedule::query()->where('name', $name)->sole()->id)->orderBy('due_date')->get()->map(static fn (ScheduleOccurrence $row): string => Dates::plain((string) $row->due_date))->all();

        $this->assertSame($days([29, 29, 29, 29, 29, 29, 29, 29, 29, 29, 29, 29, 29, 29, 28, 29]), $dates('The 29'));
        $this->assertSame($days([30, 30, 29, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 28, 30]), $dates('The 30'));
        $this->assertSame($days([31, 31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31, 31, 28, 31]), $dates('The 31'));
        $this->assertSame(['2027-12-31', '2028-01-28', '2028-02-25', '2028-03-24'], array_slice($dates('Four weeks'), 0, 4), 'by weeks, a month\'s end is nothing');
        $this->assertTheBooksCheck();
    }
}
