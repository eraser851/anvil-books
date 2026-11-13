<?php

namespace Tests\Unit\Backup;

use Anvil\Platform\Backup\BackupSchedule;
use Anvil\Platform\Backup\CatchUp;
use Anvil\Platform\Backup\CatchUpDecision;
use Anvil\Platform\SettingsStore;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The rules for making up a daily backup that a switched-off computer missed.
 * Pure logic: a list of runs, a list of the times backups were made, a clock and
 * "is a key set". The schedule is 02:30 UTC unless a test says otherwise.
 */
class CatchUpTest extends TestCase
{
    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'UTC');
    }

    /** @return array{at: string, trigger: string, status: string, file: string|null, bytes: int|null, error: string|null} */
    private function runRecord(string $time, string $trigger = 'catch-up', string $status = 'verified'): array
    {
        return ['at' => $this->at($time)->format('Y-m-d\TH:i:s\Z'), 'trigger' => $trigger, 'status' => $status, 'file' => null, 'bytes' => null, 'error' => null];
    }

    private function decide(string $now, array $backups = [], array $runs = [], bool $keySet = true): CatchUpDecision
    {
        return CatchUp::decide($runs, array_map(fn (string $time): CarbonImmutable => $this->at($time), $backups), $this->at($now), $keySet);
    }

    // Due, and not due -------------------------------------------------------------------

    public function test_a_backup_is_due_when_the_time_has_passed_and_there_is_none_from_the_last_24_hours(): void
    {
        $decision = $this->decide('2026-10-22 09:00:00', ['2026-10-21 01:00:00']);

        $this->assertTrue($decision->due());
        $this->assertSame(CatchUpDecision::DUE, $decision->reason);
        $this->assertStringContainsString('02:30', $decision->message);
        $this->assertStringContainsString('last 24 hours', $decision->message);
    }

    public function test_a_backup_is_due_when_there_has_never_been_one(): void
    {
        $this->assertTrue($this->decide('2026-10-22 09:00:00')->due());
    }

    public function test_it_is_due_from_the_minute_of_the_daily_time_and_not_before(): void
    {
        $this->assertSame(CatchUpDecision::TOO_EARLY, $this->decide('2026-10-22 02:29:59')->reason);
        $this->assertSame(CatchUpDecision::DUE, $this->decide('2026-10-22 02:30:00')->reason);
        $this->assertSame(CatchUpDecision::DUE, $this->decide('2026-10-22 23:59:59')->reason);
        $this->assertSame(CatchUpDecision::TOO_EARLY, $this->decide('2026-10-22 00:00:00')->reason);
    }

    public function test_a_missed_time_is_not_made_up_before_the_next_daily_time_comes_round_even_if_the_last_backup_is_old(): void
    {
        // Two days without a backup, and it is 01:00: today's daily backup is still to come.
        $decision = $this->decide('2026-10-22 01:00:00', ['2026-10-20 02:30:00']);

        $this->assertFalse($decision->due());
        $this->assertSame(CatchUpDecision::TOO_EARLY, $decision->reason);
        $this->assertStringContainsString("Today's backup time", $decision->message);
    }

    public function test_a_backup_from_the_last_24_hours_means_nothing_is_missing(): void
    {
        $decision = $this->decide('2026-10-22 09:00:00', ['2026-10-22 02:30:05']);

        $this->assertSame(CatchUpDecision::RECENT, $decision->reason);
        $this->assertStringContainsString('2026-10-22 02:30 UTC', $decision->message);
        $this->assertFalse($decision->due());
    }

    public function test_the_edge_of_the_24_hours(): void
    {
        $this->assertSame(CatchUpDecision::RECENT, $this->decide('2026-10-22 09:00:00', ['2026-10-21 09:00:01'])->reason, '23 h 59 m 59 s old');
        $this->assertSame(CatchUpDecision::DUE, $this->decide('2026-10-22 09:00:00', ['2026-10-21 09:00:00'])->reason, 'exactly 24 hours old');
        $this->assertSame(CatchUpDecision::DUE, $this->decide('2026-10-22 09:00:00', ['2026-10-21 08:59:59'])->reason, 'a second over');
    }

    public function test_any_backup_in_the_folder_counts_not_only_the_newest_in_the_list(): void
    {
        $decision = $this->decide('2026-10-22 09:00:00', ['2026-10-10 02:30:00', '2026-10-22 01:00:00', '2026-10-01 02:30:00']);

        $this->assertSame(CatchUpDecision::RECENT, $decision->reason);
    }

    public function test_a_backup_dated_in_the_future_does_not_count(): void
    {
        // A clock that was wrong once must not keep backups off until it catches up.
        $this->assertTrue($this->decide('2026-10-22 09:00:00', ['2026-10-30 02:30:00'])->due());
    }

    public function test_the_gap_can_be_set(): void
    {
        config(['anvil.backup.catch_up_hours' => 6]);

        $this->assertSame(CatchUpDecision::RECENT, $this->decide('2026-10-22 09:00:00', ['2026-10-22 03:30:00'])->reason, '5.5 hours old');
        $this->assertSame(CatchUpDecision::DUE, $this->decide('2026-10-22 09:00:00', ['2026-10-22 02:30:00'])->reason, '6.5 hours old');
        $this->assertStringContainsString('last 6 hours', $this->decide('2026-10-22 09:00:00', ['2026-10-22 02:30:00'])->message);

        config(['anvil.backup.catch_up_hours' => 1]);
        $this->assertStringContainsString('last 1 hour,', $this->decide('2026-10-22 09:00:00', ['2026-10-22 08:30:00'])->message);

        config(['anvil.backup.catch_up_hours' => 72]);
        $this->assertSame(CatchUpDecision::RECENT, $this->decide('2026-10-22 09:00:00', ['2026-10-20 10:00:00'])->reason);
    }

    // Once a day ------------------------------------------------------------------------

    public function test_a_catch_up_that_was_tried_since_todays_time_is_not_tried_again(): void
    {
        foreach (['verified', 'made', 'failed'] as $status) {
            $decision = $this->decide('2026-10-22 15:00:00', [], [$this->runRecord('2026-10-22 09:00:00', 'catch-up', $status)]);

            $this->assertSame(CatchUpDecision::TRIED, $decision->reason, "a {$status} catch-up counts as tried");
            $this->assertFalse($decision->due());
        }
    }

    public function test_a_catch_up_from_before_todays_time_does_not_count(): void
    {
        $this->assertTrue($this->decide('2026-10-22 09:00:00', [], [$this->runRecord('2026-10-21 09:00:00', 'catch-up', 'failed')])->due());
        $this->assertTrue($this->decide('2026-10-22 09:00:00', [], [$this->runRecord('2026-10-22 02:29:59', 'catch-up', 'failed')])->due());
    }

    public function test_only_catch_ups_count_as_tried(): void
    {
        // A scheduled run that failed this morning leaves room for one catch-up. So do runs of other kinds.
        $runs = [
            $this->runRecord('2026-10-22 02:30:00', 'scheduled', 'failed'),
            $this->runRecord('2026-10-22 03:00:00', 'manual', 'failed'),
            $this->runRecord('2026-10-22 03:10:00', 'command', 'failed'),
        ];

        $this->assertTrue($this->decide('2026-10-22 09:00:00', [], $runs)->due());
    }

    public function test_a_recent_backup_is_reported_before_a_tried_catch_up(): void
    {
        $decision = $this->decide('2026-10-22 15:00:00', ['2026-10-22 09:00:05'], [$this->runRecord('2026-10-22 09:00:00')]);

        $this->assertSame(CatchUpDecision::RECENT, $decision->reason);
    }

    // Switched off, or no key -----------------------------------------------------------------

    public function test_nothing_is_made_up_when_the_daily_backup_is_switched_off(): void
    {
        config(['anvil.backup.schedule' => false]);

        $decision = $this->decide('2026-10-22 09:00:00');

        $this->assertSame(CatchUpDecision::OFF, $decision->reason);
        $this->assertFalse(CatchUp::enabled());
    }

    public function test_the_check_can_be_switched_off_on_its_own(): void
    {
        config(['anvil.backup.catch_up' => false]);

        $this->assertSame(CatchUpDecision::OFF, $this->decide('2026-10-22 09:00:00')->reason);
        $this->assertTrue(BackupSchedule::enabled(), 'the daily backup is not affected');
    }

    public function test_with_no_key_nothing_is_due_and_the_reason_is_the_key(): void
    {
        $decision = $this->decide('2026-10-22 09:00:00', [], [], keySet: false);

        $this->assertSame(CatchUpDecision::NO_KEY, $decision->reason);
        $this->assertFalse($decision->due());
    }

    // The time zone ---------------------------------------------------------------------

    public function test_the_daily_time_is_in_the_schedules_time_zone(): void
    {
        // 02:30 in Chicago on October 22, 2026 (daylight time, UTC-5) is 07:30 UTC.
        config(['anvil.backup.timezone' => 'America/Chicago']);

        $this->assertSame(CatchUpDecision::TOO_EARLY, $this->decide('2026-10-22 07:29:00')->reason);
        $this->assertSame(CatchUpDecision::DUE, $this->decide('2026-10-22 07:30:00')->reason);
        $this->assertStringContainsString('America/Chicago', $this->decide('2026-10-22 08:00:00')->message);
    }

    public function test_with_no_time_zone_named_for_the_backups_the_daily_time_is_on_the_installs_clock(): void
    {
        // The install is in Chicago (Settings > General); ANVIL_BACKUP_TIMEZONE is not set.
        app(SettingsStore::class)->write(['business' => ['name' => 'Test Studio'], 'timezone' => 'America/Chicago']);

        // 7 p.m. on November 10 in Chicago (01:00 UTC on the 11th): today's 02:30 passed this
        // morning, so a missed backup is made up. On a UTC clock it would be "too early".
        $this->assertSame(CatchUpDecision::DUE, $this->decide('2026-11-11 01:00:00')->reason);

        // 11 p.m. the same evening (05:00 UTC): still November 10 there, and still due.
        $this->assertSame(CatchUpDecision::DUE, $this->decide('2026-11-11 05:00:00')->reason);
        $this->assertStringContainsString('America/Chicago', $this->decide('2026-11-11 05:00:00')->message);

        // 1 a.m. on November 11 in Chicago (07:00 UTC): today's 02:30 has not come yet.
        $this->assertSame(CatchUpDecision::TOO_EARLY, $this->decide('2026-11-11 07:00:00')->reason);
        $this->assertSame(CatchUpDecision::DUE, $this->decide('2026-11-11 08:30:00')->reason);

        // A time zone named for the backups wins.
        config(['anvil.backup.timezone' => 'UTC']);
        $this->assertSame(CatchUpDecision::DUE, $this->decide('2026-11-11 07:00:00')->reason);
    }

    public function test_a_daily_time_that_does_not_exist_on_a_clock_change_day_moves_to_the_hour_after(): void
    {
        // Chicago, March 14, 2027: 02:00 became 03:00, so 02:30 did not happen. The scheduler skips that day;
        // the check treats the time as 03:30 (08:30 UTC) and makes the backup then.
        config(['anvil.backup.timezone' => 'America/Chicago']);

        $this->assertSame(CatchUpDecision::TOO_EARLY, $this->decide('2027-03-14 08:15:00')->reason);
        $this->assertSame(CatchUpDecision::DUE, $this->decide('2027-03-14 08:30:00')->reason);
    }

    public function test_a_time_that_is_not_valid_is_the_default_one(): void
    {
        config(['anvil.backup.time' => 'midnight']);

        $this->assertSame(CatchUpDecision::TOO_EARLY, $this->decide('2026-10-22 02:00:00')->reason);
        $this->assertSame(CatchUpDecision::DUE, $this->decide('2026-10-22 02:30:00')->reason);
    }

    // The settings ---------------------------------------------------------------------

    /** @return array<string, array{mixed, int}> */
    public static function hourSettings(): array
    {
        return [
            'the default' => [24, 24],
            'a text number' => ['12', 12],
            'spaces round it' => [' 12 ', 12],
            'a week' => [168, 168],
            'the longest' => [8760, 8760],
            'one hour' => [1, 1],
            'zero' => [0, 24],
            'negative' => [-5, 24],
            'too long' => [8761, 24],
            'a fraction' => ['1.5', 24],
            'words' => ['daily', 24],
            'nothing' => [null, 24],
            'empty' => ['', 24],
            'a float' => [12.0, 24],
            'true' => [true, 24],
            'huge' => ['99999999999', 24],
            'with a sign' => ['+5', 24],
        ];
    }

    #[DataProvider('hourSettings')]
    public function test_the_gap_in_hours_is_a_whole_number_from_1_to_8760_and_otherwise_24(mixed $setting, int $hours): void
    {
        config(['anvil.backup.catch_up_hours' => $setting]);

        $this->assertSame($hours, CatchUp::hours());
    }

    /** @return array<string, array{mixed, bool}> */
    public static function switches(): array
    {
        return [
            'on' => [true, true],
            'the text false' => ['false', false],
            'off' => ['off', false],
            'zero' => ['0', false],
            'not set' => [null, true],
            'something odd' => ['maybe', true],
        ];
    }

    #[DataProvider('switches')]
    public function test_the_check_can_be_switched_off_with_a_clear_no(mixed $setting, bool $enabled): void
    {
        config(['anvil.backup.catch_up' => $setting]);

        $this->assertSame($enabled, CatchUp::enabled());
    }

    public function test_the_hourly_check_runs_half_an_hour_from_the_daily_backup(): void
    {
        $this->assertSame(0, CatchUp::minute());

        foreach ([['06:00', 30], ['23:45', 15], ['12:15', 45], ['00:00', 30], ['10:30', 0], ['10:31', 1]] as [$time, $minute]) {
            config(['anvil.backup.time' => $time]);

            $this->assertSame($minute, CatchUp::minute(), $time);
        }
    }
}
