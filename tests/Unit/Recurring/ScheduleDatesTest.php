<?php

namespace Tests\Unit\Recurring;

use App\Recurring\ScheduleDates;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The dates of a schedule (App\Recurring\ScheduleDates): written out by hand
 * for what a person would check on a calendar, against the recurring fixture's,
 * and against a slow way of working them out that shares nothing with the
 * class: it walks the calendar a day at a time and asks of each day whether it
 * is one.
 */
class ScheduleDatesTest extends TestCase
{
    /** @return array<string, array{ScheduleDates, string, list<string>}> */
    public static function written(): array
    {
        return [
            'monthly on the 31st, through a leap February' => [new ScheduleDates('2027-12-31', 1, 'month'), '2028-05-31', ['2027-12-31', '2028-01-31', '2028-02-29', '2028-03-31', '2028-04-30', '2028-05-31']],
            'monthly on the 31st, through a common February' => [new ScheduleDates('2027-01-31', 1, 'month'), '2027-04-29', ['2027-01-31', '2027-02-28', '2027-03-31']],
            'monthly on the 30th' => [new ScheduleDates('2027-01-30', 1, 'month'), '2027-04-30', ['2027-01-30', '2027-02-28', '2027-03-30', '2027-04-30']],
            'monthly on the 29th' => [new ScheduleDates('2026-12-29', 1, 'month'), '2027-03-31', ['2026-12-29', '2027-01-29', '2027-02-28', '2027-03-29']],
            'monthly on the 30th, through a leap February and a common one' => [new ScheduleDates('2027-12-30', 1, 'month', null, 16), '2030-01-01', ['2027-12-30', '2028-01-30', '2028-02-29', '2028-03-30', '2028-04-30', '2028-05-30', '2028-06-30', '2028-07-30', '2028-08-30', '2028-09-30', '2028-10-30', '2028-11-30', '2028-12-30', '2029-01-30', '2029-02-28', '2029-03-30']],
            'monthly on the 29th, through a leap February and a common one' => [new ScheduleDates('2027-12-29', 1, 'month', null, 16), '2030-01-01', ['2027-12-29', '2028-01-29', '2028-02-29', '2028-03-29', '2028-04-29', '2028-05-29', '2028-06-29', '2028-07-29', '2028-08-29', '2028-09-29', '2028-10-29', '2028-11-29', '2028-12-29', '2029-01-29', '2029-02-28', '2029-03-29']],
            'monthly on the 31st, through a leap February and a common one' => [new ScheduleDates('2027-12-31', 1, 'month', null, 16), '2030-01-01', ['2027-12-31', '2028-01-31', '2028-02-29', '2028-03-31', '2028-04-30', '2028-05-31', '2028-06-30', '2028-07-31', '2028-08-31', '2028-09-30', '2028-10-31', '2028-11-30', '2028-12-31', '2029-01-31', '2029-02-28', '2029-03-31']],
            'every two months from December 31' => [new ScheduleDates('2027-12-31', 2, 'month'), '2028-08-31', ['2027-12-31', '2028-02-29', '2028-04-30', '2028-06-30', '2028-08-31']],
            'every week from the 29th' => [new ScheduleDates('2028-01-29', 1, 'week'), '2028-03-11', ['2028-01-29', '2028-02-05', '2028-02-12', '2028-02-19', '2028-02-26', '2028-03-04', '2028-03-11']],
            'every week from the 30th' => [new ScheduleDates('2028-01-30', 1, 'week'), '2028-03-12', ['2028-01-30', '2028-02-06', '2028-02-13', '2028-02-20', '2028-02-27', '2028-03-05', '2028-03-12']],
            'every four weeks from the 31st' => [new ScheduleDates('2028-01-31', 4, 'week'), '2028-05-22', ['2028-01-31', '2028-02-28', '2028-03-27', '2028-04-24', '2028-05-22']],
            'every week from the 31st, in a common year' => [new ScheduleDates('2027-01-31', 1, 'week'), '2027-03-07', ['2027-01-31', '2027-02-07', '2027-02-14', '2027-02-21', '2027-02-28', '2027-03-07']],
            'monthly on the 28th is not the last day' => [new ScheduleDates('2027-02-28', 1, 'month'), '2027-04-30', ['2027-02-28', '2027-03-28', '2027-04-28']],
            'every three months from November 30' => [new ScheduleDates('2027-11-30', 3, 'month'), '2028-08-30', ['2027-11-30', '2028-02-29', '2028-05-30', '2028-08-30']],
            'every year from a leap day' => [new ScheduleDates('2028-02-29', 12, 'month'), '2032-12-31', ['2028-02-29', '2029-02-28', '2030-02-28', '2031-02-28', '2032-02-29']],
            'every week' => [new ScheduleDates('2027-12-27', 1, 'week'), '2028-01-10', ['2027-12-27', '2028-01-03', '2028-01-10']],
            'every two weeks over a leap day' => [new ScheduleDates('2028-02-18', 2, 'week'), '2028-03-31', ['2028-02-18', '2028-03-03', '2028-03-17', '2028-03-31']],
            'the day before the first date' => [new ScheduleDates('2027-05-05', 1, 'month'), '2027-05-04', []],
            'the first date itself' => [new ScheduleDates('2027-05-05', 1, 'month'), '2027-05-05', ['2027-05-05']],
            'a last date the rule falls on' => [new ScheduleDates('2027-05-05', 1, 'month', '2027-07-05'), '2028-01-01', ['2027-05-05', '2027-06-05', '2027-07-05']],
            'a last date a day short of one' => [new ScheduleDates('2027-05-05', 1, 'month', '2027-07-04'), '2028-01-01', ['2027-05-05', '2027-06-05']],
            'a last date that is the first' => [new ScheduleDates('2027-05-05', 1, 'month', '2027-05-05'), '2028-01-01', ['2027-05-05']],
            'a last date still to come' => [new ScheduleDates('2027-05-05', 1, 'month', '2027-07-05'), '2027-06-30', ['2027-05-05', '2027-06-05']],
            'three times' => [new ScheduleDates('2027-01-31', 1, 'month', null, 3), '2028-01-01', ['2027-01-31', '2027-02-28', '2027-03-31']],
            'three times, two of them yet' => [new ScheduleDates('2027-01-31', 1, 'month', null, 3), '2027-03-30', ['2027-01-31', '2027-02-28']],
            'once' => [new ScheduleDates('2027-05-05', 1, 'week', null, 1), '2028-01-01', ['2027-05-05']],
        ];
    }

    /** @param list<string> $dates */
    #[DataProvider('written')]
    public function test_the_dates_are_those_of_a_calendar(ScheduleDates $schedule, string $through, array $dates): void
    {
        $this->assertSame($dates, $schedule->through($through));
    }

    public function test_the_recurring_fixtures_dates(): void
    {
        $read = static fn (string $file): array => json_decode((string) file_get_contents(__DIR__."/../../Support/LarkspurRecurring/{$file}.json"), true, 512, JSON_THROW_ON_ERROR);
        $expected = $read('expected');
        $this->assertCount(5, $expected['schedules']);

        foreach ($expected['schedules'] as $row) {
            $dates = new ScheduleDates($row['first_date'], $row['every'], $row['unit'], $row['last_date'], $row['times']);
            $this->assertSame($row['dates'], $dates->through($row['dates_shown_through']), $row['name']);

            if ($row['key'] === 'schedule-insurance') {
                $twelve = array_column($expected['insurance_dates'], 'date') ?: $expected['insurance_dates'];
                $this->assertCount(12, $twelve);
                $this->assertSame($twelve, $dates->through('2099-12-31'), 'twelve times and no more');
                $this->assertContains('2028-02-29', $twelve);
                $this->assertNull($dates->after('2028-11-30'));
            }
        }
    }

    public function test_every_rule_agrees_with_a_walk_through_the_calendar(): void
    {
        mt_srand(20271231);
        $day = new DateInterval('P1D');

        for ($case = 0; $case < 400; $case++) {
            $unit = mt_rand(0, 2) === 0 ? 'week' : 'month';
            $every = mt_rand(1, $unit === 'week' ? 9 : 14);
            // Half of them begin on one of a month's last days, where the rule has something to do.
            $first = new DateTimeImmutable(sprintf('%d-%02d-01', mt_rand(2023, 2029), mt_rand(1, 12)));
            $length = (int) $first->format('t');
            $first = $first->setDate((int) $first->format('Y'), (int) $first->format('n'), mt_rand(0, 1) === 0 ? mt_rand(1, $length) : mt_rand(28, $length));
            $until = $first->modify('+'.mt_rand(0, 1500).' days');
            $last = mt_rand(0, 2) === 0 ? $first->modify('+'.mt_rand(0, 900).' days') : null;
            $times = $last === null && mt_rand(0, 1) === 0 ? mt_rand(1, 30) : null;

            $walked = [];
            for ([$on, $passed] = [$first, 0]; $on <= $until && ($last === null || $on <= $last) && ($times === null || count($walked) < $times); [$on, $passed] = [$on->add($day), $passed + 1]) {
                $months = 12 * ((int) $on->format('Y') - (int) $first->format('Y')) + (int) $on->format('n') - (int) $first->format('n');
                $isOne = $unit === 'week'
                    ? $passed % (7 * $every) === 0
                    : $months % $every === 0 && (int) $on->format('j') === min((int) $first->format('j'), (int) $on->format('t'));

                if ($isOne) {
                    $walked[] = $on->format('Y-m-d');
                }
            }

            $dates = new ScheduleDates($first->format('Y-m-d'), $every, $unit, $last?->format('Y-m-d'), $times);
            $what = "case {$case}: every {$every} {$unit} from {$dates->first} until {$until->format('Y-m-d')}, last {$dates->last}, times {$times}";
            $this->assertSame($walked, $dates->through($until->format('Y-m-d')), $what);

            // The two shorter questions agree with the long one.
            foreach ($walked as $index => $date) {
                $this->assertTrue($dates->has($date), $what);
                $this->assertFalse($dates->has((new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d')), $what);

                if (isset($walked[$index + 1])) {
                    $this->assertSame($walked[$index + 1], $dates->after($date), $what);
                }
            }

            $this->assertSame($dates->first, $dates->after($first->modify('-1 day')->format('Y-m-d')), $what);
        }
    }

    public function test_the_next_date_ends_with_the_schedule(): void
    {
        $this->assertSame('2027-06-05', (new ScheduleDates('2027-05-05', 1, 'month', '2027-06-05'))->after('2027-05-05'));
        $this->assertNull((new ScheduleDates('2027-05-05', 1, 'month', '2027-06-05'))->after('2027-06-05'));
        $this->assertNull((new ScheduleDates('2027-05-05', 1, 'month', '2027-06-04'))->after('2027-05-05'));
        $this->assertNull((new ScheduleDates('2027-05-05', 1, 'month', '2027-06-04'))->after('2027-08-01'), 'a day after its end');
        $this->assertNull((new ScheduleDates('2027-05-05', 1, 'month', null, 1))->after('2027-05-05'));
        $this->assertSame('2027-05-05', (new ScheduleDates('2027-05-05', 1, 'month', null, 1))->after('2026-01-01'));
    }

    /** @return array<string, array{int, string, int|null}> */
    public static function senseless(): array
    {
        return ['no weeks' => [0, 'week', null], 'fewer than none' => [-1, 'month', null], 'days' => [1, 'day', null], 'no times' => [1, 'month', 0]];
    }

    #[DataProvider('senseless')]
    public function test_a_rule_with_no_sense_is_refused(int $every, string $unit, ?int $times): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ScheduleDates('2027-05-05', $every, $unit, null, $times);
    }
}
