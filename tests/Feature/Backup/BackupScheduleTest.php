<?php

namespace Tests\Feature\Backup;

use Anvil\Platform\Backup\BackupSchedule;
use Anvil\Platform\SettingsStore;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\TestCase;

/**
 * The daily backup in Laravel's scheduler: that the entry exists, runs the right
 * command at the configured time, and that a typo in the settings does not
 * switch backups off.
 */
class BackupScheduleTest extends TestCase
{
    use RunsOnEngines;

    /** The daily backup entry, from a schedule built fresh from the current settings. */
    private function entries(): array
    {
        return array_values(array_filter(
            $this->allEntries(),
            static fn (Event $event): bool => ! str_contains((string) $event->command, 'catch-up')
        ));
    }

    /** The hourly catch-up entry (see BackupCatchUpTest for what it does). */
    private function catchUpEntries(): array
    {
        return array_values(array_filter(
            $this->allEntries(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'anvil:backup:catch-up')
        ));
    }

    /** Every backup entry of a schedule built fresh from the current settings. */
    private function allEntries(): array
    {
        $schedule = new Schedule;
        BackupSchedule::register($schedule);

        return array_values(array_filter(
            $schedule->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'anvil:backup')
        ));
    }

    public function test_the_application_has_a_daily_backup_in_its_schedule(): void
    {
        // The real schedule, as routes/console.php built it when the console started.
        $events = array_values(array_filter(
            app(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'anvil:backup') && ! str_contains((string) $event->command, 'catch-up')
        ));

        $this->assertCount(1, $events);
        $this->assertStringContainsString('anvil:backup', (string) $events[0]->command);
        $this->assertStringContainsString('--scheduled', (string) $events[0]->command);
        $this->assertSame('30 2 * * *', $events[0]->expression);
        $this->assertSame('Make an encrypted backup of this install', $events[0]->description);
    }

    public function test_it_shows_in_the_schedule_list(): void
    {
        [$exit, $output] = $this->artisanRun('schedule:list');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('30 2 * * *', $output);
        $this->assertStringContainsString('anvil:backup --scheduled', $output);
        $this->assertStringContainsString('anvil:backup:catch-up --scheduled', $output);
    }

    public function test_the_default_is_half_past_two_every_day(): void
    {
        $entries = $this->entries();

        $this->assertCount(1, $entries);
        $this->assertSame('30 2 * * *', $entries[0]->expression);
        $this->assertSame('02:30', BackupSchedule::time());
        $this->assertSame('30 2 * * *', BackupSchedule::expression());
        $this->assertSame('UTC', (string) $entries[0]->timezone);
    }

    public function test_the_time_is_configurable(): void
    {
        config(['anvil.backup.time' => '23:45']);

        $this->assertSame('45 23 * * *', $this->entries()[0]->expression);
        $this->assertSame('23:45', BackupSchedule::time());
    }

    /** @return array<string, array{mixed}> */
    public static function badTimes(): array
    {
        return [
            'hours out of range' => ['25:00'],
            'minutes out of range' => ['12:60'],
            'no colon' => ['0230'],
            'words' => ['midnight'],
            'seconds' => ['02:30:00'],
            'empty' => [''],
            'nothing' => [null],
            'a number' => [230],
            'one digit' => ['2:30'],
        ];
    }

    #[DataProvider('badTimes')]
    public function test_a_time_that_is_not_a_time_falls_back_to_the_default_and_does_not_switch_backups_off(mixed $time): void
    {
        config(['anvil.backup.time' => $time]);

        $entries = $this->entries();

        $this->assertCount(1, $entries);
        $this->assertSame('30 2 * * *', $entries[0]->expression);
    }

    public function test_the_time_zone_is_configurable_and_a_wrong_one_or_none_means_the_installs(): void
    {
        config(['anvil.backup.timezone' => 'America/Chicago']);
        $this->assertSame('America/Chicago', (string) $this->entries()[0]->timezone);
        $this->assertSame('America/Chicago', BackupSchedule::timezone());

        config(['anvil.backup.timezone' => 'Mars/Olympus']);
        $this->assertSame('UTC', (string) $this->entries()[0]->timezone);

        // With no time zone named for the backups, the daily time is on the install's own
        // clock (Settings > General), so 02:30 is half past two at night where the business is.
        app(SettingsStore::class)->write(['business' => ['name' => 'Test Studio'], 'timezone' => 'Europe/Berlin']);

        config(['anvil.backup.timezone' => null]);
        $this->assertSame('Europe/Berlin', BackupSchedule::timezone());
        $this->assertSame('Europe/Berlin', (string) $this->entries()[0]->timezone);

        config(['anvil.backup.timezone' => 'Mars/Olympus']);
        $this->assertSame('Europe/Berlin', BackupSchedule::timezone());

        // A time zone named for the backups still wins over the install's.
        config(['anvil.backup.timezone' => 'America/Chicago']);
        $this->assertSame('America/Chicago', BackupSchedule::timezone());

        // The application's own setting is not the install's clock: stored timestamps stay in UTC.
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_the_entry_is_due_at_that_time_and_not_a_minute_either_side(): void
    {
        $event = $this->entries()[0];

        foreach ([['2026-10-22 02:30:00', true], ['2026-10-22 02:30:59', true], ['2026-10-22 02:29:59', false], ['2026-10-22 02:31:00', false], ['2026-10-23 02:30:10', true], ['2026-10-22 14:30:00', false]] as [$time, $due]) {
            $this->travelTo(CarbonImmutable::parse($time, 'UTC'));

            $this->assertSame($due, $event->isDue($this->app), $time);
        }
    }

    public function test_the_entry_follows_its_time_zone(): void
    {
        config(['anvil.backup.timezone' => 'America/Chicago']);
        $event = $this->entries()[0];

        // 02:30 in Chicago in late October is 07:30 UTC (daylight time, UTC-5).
        $this->travelTo(CarbonImmutable::parse('2026-10-22 07:30:00', 'UTC'));
        $this->assertTrue($event->isDue($this->app));

        $this->travelTo(CarbonImmutable::parse('2026-10-22 02:30:00', 'UTC'));
        $this->assertFalse($event->isDue($this->app));
    }

    /** @return array<string, array{mixed, bool}> */
    public static function switches(): array
    {
        return [
            'true' => [true, true],
            'the text true' => ['true', true],
            'one' => ['1', true],
            'on' => ['on', true],
            'false' => [false, false],
            'the text false' => ['false', false],
            'zero' => ['0', false],
            'off' => ['off', false],
            'no' => ['no', false],
            'not set' => [null, true],
            'empty' => ['', true],
            'something odd' => ['maybe', true],
        ];
    }

    #[DataProvider('switches')]
    public function test_the_schedule_can_be_switched_off(mixed $setting, bool $enabled): void
    {
        config(['anvil.backup.schedule' => $setting]);

        $this->assertSame($enabled, BackupSchedule::enabled());
        $this->assertCount($enabled ? 1 : 0, $this->entries());
        $this->assertCount($enabled ? 1 : 0, $this->catchUpEntries(), 'the catch-up check goes with the daily backup');
    }

    public function test_the_scheduler_runs_the_command_that_exists(): void
    {
        $command = $this->entries()[0]->command;

        // "'php' 'artisan' anvil:backup '--scheduled'" - the part after artisan is a registered command and a known option.
        $this->assertMatchesRegularExpression('/artisan.* anvil:backup .*--scheduled/', (string) $command);
        $this->assertArrayHasKey('anvil:backup', Artisan::all());
        $this->assertTrue(Artisan::all()['anvil:backup']->getDefinition()->hasOption('scheduled'));
    }

    // The hourly catch-up entry ---------------------------------------------------------

    public function test_there_is_an_hourly_check_for_a_missed_backup_half_an_hour_from_the_daily_one(): void
    {
        $events = $this->catchUpEntries();

        $this->assertCount(1, $events);
        $this->assertStringContainsString('--scheduled', (string) $events[0]->command);
        $this->assertSame('0 * * * *', $events[0]->expression, 'the daily backup is at :30, so the check is at :00');
        $this->assertSame('Make the daily backup now if it was missed', $events[0]->description);
        $this->assertSame('UTC', (string) $events[0]->timezone);
    }

    public function test_the_hourly_check_follows_the_daily_time_so_the_two_never_start_together(): void
    {
        foreach ([['02:30', '0'], ['23:45', '15'], ['06:00', '30'], ['12:15', '45'], ['00:59', '29']] as [$time, $minute]) {
            config(['anvil.backup.time' => $time]);

            $this->assertSame($minute.' * * * *', $this->catchUpEntries()[0]->expression, $time);
        }
    }

    public function test_the_hourly_check_follows_the_time_zone(): void
    {
        config(['anvil.backup.timezone' => 'America/Chicago']);

        $this->assertSame('America/Chicago', (string) $this->catchUpEntries()[0]->timezone);
    }

    public function test_the_hourly_check_can_be_switched_off_on_its_own_and_the_daily_backup_stays(): void
    {
        config(['anvil.backup.catch_up' => false]);

        $this->assertCount(1, $this->entries());
        $this->assertSame([], $this->catchUpEntries());
    }

    public function test_the_hourly_check_runs_the_command_that_exists(): void
    {
        $this->assertArrayHasKey('anvil:backup:catch-up', Artisan::all());
        $this->assertTrue(Artisan::all()['anvil:backup:catch-up']->getDefinition()->hasOption('scheduled'));
    }

    public function test_the_hourly_entry_is_due_every_hour_at_its_minute_and_not_at_other_times(): void
    {
        $event = $this->catchUpEntries()[0];

        foreach ([['2026-10-22 09:00:00', true], ['2026-10-22 10:00:30', true], ['2026-10-22 09:30:00', false], ['2026-10-22 09:01:00', false], ['2026-10-22 02:30:00', false]] as [$time, $due]) {
            $this->travelTo(CarbonImmutable::parse($time, 'UTC'));

            $this->assertSame($due, $event->isDue($this->app), $time);
        }
    }
}
