<?php

namespace Tests\Feature\Backup;

use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Backup\BackupRuns;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\InstallState;
use Carbon\CarbonImmutable;
use ReflectionMethod;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * Making up a daily backup that a switched-off computer missed: php artisan
 * anvil:backup:catch-up, which the scheduler runs every hour and the desktop app
 * runs when it starts. The rules themselves are in Tests\Unit\Backup\CatchUpTest;
 * these tests are about what the command does with them: that it makes a real,
 * checked backup, records it as a catch-up, never makes two, never runs beside
 * another backup, and leaves a computer that was on all night with one backup a day.
 *
 * The schedule is 02:30 UTC. "Off" below means the daily run did not happen.
 */
class BackupCatchUpTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();

        // The times in these tests are on a UTC clock. The install they fill keeps Chicago
        // time, which the daily backup would follow, so the backups' own time zone is named.
        config(['anvil.backup.timezone' => 'UTC']);
    }

    /** @return list<array{at: string, trigger: string, status: string, file: string|null, bytes: int|null, error: string|null}> */
    private function runs(): array
    {
        return app(BackupRuns::class)->all();
    }

    /** @return list<string> */
    private function triggers(): array
    {
        return array_column($this->runs(), 'trigger');
    }

    /** The check as the scheduler or the desktop app runs it, at this time. @return array{int, string} */
    private function check(string $time, bool $scheduled = true): array
    {
        $this->travelTo(CarbonImmutable::parse($time, 'UTC'));

        return $this->artisanRun('anvil:backup:catch-up', $scheduled ? ['--scheduled' => true] : []);
    }

    /** The daily backup as the scheduler runs it, at this time. */
    private function daily(string $time): int
    {
        $this->travelTo(CarbonImmutable::parse($time, 'UTC'));

        return $this->artisanRun('anvil:backup', ['--scheduled' => true])[0];
    }

    // It makes the missed backup -----------------------------------------------------------

    public function test_a_missed_day_is_made_up_as_a_real_checked_backup_and_recorded_as_a_catch_up(): void
    {
        $this->assertSame(0, $this->daily('2026-10-21 02:30:00'));

        // The computer was off at 02:30 on the 22nd and is switched on at 09:15.
        [$exit, $output] = $this->check('2026-10-22 09:15:00');

        $this->assertSame(0, $exit, $output);
        $this->assertSame(['anvil-books-backup-20261021-023000.anvilbak', 'anvil-books-backup-20261022-091500.anvilbak'], $this->backupNames());

        $last = $this->runs()[0];
        $this->assertSame('catch-up', $last['trigger']);
        $this->assertSame('verified', $last['status'], 'checked after it was made, like every backup');
        $this->assertSame('anvil-books-backup-20261022-091500.anvilbak', $last['file']);
        $this->assertNull($last['error']);
        $this->assertSame(['catch-up', 'scheduled'], $this->triggers());

        // It is a backup that can be opened with the key.
        $path = $this->backupsFolder().DIRECTORY_SEPARATOR.$last['file'];
        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $path]);
        $this->assertSame(0, $exit, $output);

        $this->assertSame([], $this->workFilesLeft());
    }

    public function test_the_command_says_what_it_made_and_why(): void
    {
        [$exit, $output] = $this->check('2026-10-22 09:15:00', scheduled: false);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Catch-up backup made and checked', $output);
        $this->assertStringContainsString('anvil-books-backup-20261022-091500.anvilbak', $output);
        $this->assertStringContainsString("Today's backup time (02:30, UTC) has passed and there is no backup from the last 24 hours.", $output);
    }

    public function test_a_computer_that_never_had_a_backup_gets_one(): void
    {
        [$exit] = $this->check('2026-10-22 15:00:00');

        $this->assertSame(0, $exit);
        $this->assertSame(['catch-up'], $this->triggers());
    }

    // It makes nothing when nothing is missing ------------------------------------------------

    public function test_a_backup_from_this_morning_means_nothing_is_made(): void
    {
        $this->assertSame(0, $this->daily('2026-10-22 02:30:00'));
        $before = $this->backupNames();

        [$exit, $output] = $this->check('2026-10-22 09:15:00', scheduled: false);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Nothing to catch up.', $output);
        $this->assertStringContainsString('There is a backup from 2026-10-22 02:30 UTC', $output);
        $this->assertSame($before, $this->backupNames());
        $this->assertSame(['scheduled'], $this->triggers(), 'a check that makes nothing records nothing');
    }

    public function test_the_scheduler_run_is_silent_when_nothing_is_due(): void
    {
        $this->assertSame(0, $this->daily('2026-10-22 02:30:00'));

        [$exit, $output] = $this->check('2026-10-22 09:15:00');

        $this->assertSame(0, $exit);
        $this->assertSame('', trim($output));
    }

    public function test_a_manual_backup_this_morning_also_means_nothing_is_missing(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-22 08:00:00', 'UTC'));
        $this->makeBackup('manual');

        [$exit] = $this->check('2026-10-22 09:00:00');

        $this->assertSame(0, $exit);
        $this->assertSame(['manual'], $this->triggers());
    }

    public function test_nothing_is_made_before_todays_daily_time_even_when_the_last_backup_is_old(): void
    {
        $this->assertSame(0, $this->daily('2026-10-19 02:30:00'));

        [$exit] = $this->check('2026-10-22 01:00:00');

        $this->assertSame(0, $exit);
        $this->assertSame(['scheduled'], $this->triggers());
    }

    public function test_a_deleted_backup_is_not_counted(): void
    {
        $this->assertSame(0, $this->daily('2026-10-22 02:30:00'));
        unlink($this->backupsFolder().DIRECTORY_SEPARATOR.'anvil-books-backup-20261022-023000.anvilbak');

        [$exit] = $this->check('2026-10-22 09:15:00');

        $this->assertSame(0, $exit);
        $this->assertSame(['catch-up', 'scheduled'], $this->triggers());
    }

    // Never two -----------------------------------------------------------------------------------

    public function test_two_checks_one_after_the_other_make_one_backup(): void
    {
        $this->check('2026-10-22 09:15:00');
        [$exit] = $this->check('2026-10-22 09:15:30');
        $this->check('2026-10-22 09:16:00');

        $this->assertSame(0, $exit);
        $this->assertCount(1, $this->backupNames());
        $this->assertSame(['catch-up'], $this->triggers());
    }

    public function test_a_check_that_finds_another_backup_running_ends_quietly_and_records_nothing(): void
    {
        mkdir($this->backupsFolder(), 0700, true);
        $holder = fopen($this->backupsFolder().DIRECTORY_SEPARATOR.'.anvil-backup.lock', 'c');
        $this->assertTrue(flock($holder, LOCK_EX | LOCK_NB));

        [$exit, $output] = $this->check('2026-10-22 09:15:00');
        $this->assertSame(0, $exit, $output);
        $this->assertSame('', trim($output));

        [$exit, $output] = $this->check('2026-10-22 09:16:00', scheduled: false);
        $this->assertSame(0, $exit, 'not a failure: the backup that holds the lock records itself');
        $this->assertStringContainsString('Another backup or restore is running right now', $output);

        $this->assertSame([], $this->backupNames());
        $this->assertSame([], $this->runs());

        flock($holder, LOCK_UN);
        fclose($holder);

        // Once the other backup is finished, the next check still makes it up.
        [$exit] = $this->check('2026-10-22 10:00:00');
        $this->assertSame(0, $exit);
        $this->assertSame(['catch-up'], $this->triggers());
    }

    public function test_the_rules_are_checked_again_once_the_lock_is_held(): void
    {
        // Another check made the backup between this one's first look and its turn at the lock:
        // the second look says it is no longer needed, and nothing is made.
        $make = new ReflectionMethod(BackupService::class, 'make');
        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:15:00', 'UTC'));

        $result = $make->invoke(app(BackupService::class), 'catch-up', true, fn (): bool => false);

        $this->assertNull($result);
        $this->assertSame([], $this->backupNames());
        $this->assertSame([], $this->runs());

        // The lock was let go of: the next one goes ahead.
        [$exit] = $this->check('2026-10-22 09:16:00');
        $this->assertSame(0, $exit);
        $this->assertSame(['catch-up'], $this->triggers());
    }

    // One try a day ---------------------------------------------------------------------------------

    public function test_a_catch_up_that_fails_is_recorded_once_and_not_tried_again_that_day(): void
    {
        file_put_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json', '{ damaged');

        [$exit, $output] = $this->check('2026-10-22 09:00:00');
        $this->assertSame(1, $exit, 'a failure is a failure for the scheduler');
        $this->assertStringContainsString('settings file in the data folder could not be read', $output);

        $first = $this->runs();
        $this->assertCount(1, $first);
        $this->assertSame('failed', $first[0]['status']);
        $this->assertSame('catch-up', $first[0]['trigger']);

        // Hourly after that, all day: nothing more is tried and the run log does not fill up.
        foreach (range(10, 23) as $hour) {
            [$exit] = $this->check(sprintf('2026-10-22 %02d:00:00', $hour));
            $this->assertSame(0, $exit, "hour {$hour}");
        }

        $this->assertSame($first, $this->runs());
        $this->assertSame([], $this->backupNames());
    }

    public function test_the_next_days_time_starts_a_new_day_of_trying(): void
    {
        $settings = $this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json';
        file_put_contents($settings, '{ damaged');
        $this->check('2026-10-22 09:00:00');

        unlink($settings);

        [$exit] = $this->check('2026-10-22 12:00:00');
        $this->assertSame(0, $exit);
        $this->assertSame(['catch-up'], $this->triggers(), 'still the same day: not tried again, even though it would work now');

        [$exit] = $this->check('2026-10-23 03:00:00');
        $this->assertSame(0, $exit);
        $this->assertSame(['catch-up', 'catch-up'], $this->triggers());
        $this->assertSame(['verified', 'failed'], array_column($this->runs(), 'status'));
        $this->assertCount(1, $this->backupNames());
    }

    public function test_a_daily_run_that_failed_gets_one_catch_up_retry(): void
    {
        $settings = $this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json';
        file_put_contents($settings, '{ damaged');
        $this->assertSame(1, $this->daily('2026-10-22 02:30:00'));

        unlink($settings);

        [$exit] = $this->check('2026-10-22 03:00:00');

        $this->assertSame(0, $exit);
        $this->assertSame(['catch-up', 'scheduled'], $this->triggers());
        $this->assertSame(['verified', 'failed'], array_column($this->runs(), 'status'));
    }

    // Nothing to do, or nothing that can be done -------------------------------------------------------

    public function test_with_no_key_the_check_stays_quiet_and_records_nothing(): void
    {
        unlink(app(KeySource::class)->defaultKeyFilePath());

        [$exit, $output] = $this->check('2026-10-22 09:00:00');
        $this->assertSame(0, $exit, $output);
        $this->assertSame('', trim($output));

        [$exit, $output] = $this->check('2026-10-22 10:00:00', scheduled: false);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('No backup key is set, so no backup can be made.', $output);

        $this->assertSame([], $this->runs(), 'the daily run records the missing key; the hourly check must not fill the log with it');
        $this->assertDirectoryDoesNotExist($this->backupsFolder());
    }

    public function test_before_setup_has_finished_it_is_quiet_and_does_nothing(): void
    {
        unlink(app(InstallState::class)->path());

        [$exit, $output] = $this->check('2026-10-22 09:00:00');
        $this->assertSame(0, $exit);
        $this->assertSame('', trim($output));

        [$exit, $output] = $this->check('2026-10-22 09:01:00', scheduled: false);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Setup has not finished', $output);

        $this->assertSame([], $this->runs());
        $this->assertDirectoryDoesNotExist($this->backupsFolder());
    }

    public function test_it_does_nothing_when_the_daily_backup_is_switched_off(): void
    {
        config(['anvil.backup.schedule' => false]);

        [$exit, $output] = $this->check('2026-10-22 09:00:00', scheduled: false);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('switched off', $output);
        $this->assertSame([], $this->runs());
    }

    public function test_it_does_nothing_when_the_check_itself_is_switched_off(): void
    {
        config(['anvil.backup.catch_up' => false]);

        [$exit] = $this->check('2026-10-22 09:00:00');

        $this->assertSame(0, $exit);
        $this->assertSame([], $this->runs());
        $this->assertDirectoryDoesNotExist($this->backupsFolder());
    }

    public function test_a_key_that_is_set_but_cannot_be_used_is_one_recorded_failure_a_day(): void
    {
        config(['anvil.backup.passphrase' => 'too short']);

        [$exit, $output] = $this->check('2026-10-22 09:00:00');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('too short', $output);

        $this->check('2026-10-22 10:00:00');
        $this->check('2026-10-22 11:00:00');

        $this->assertCount(1, $this->runs());
        $this->assertSame('catch-up', $this->runs()[0]['trigger']);
    }

    public function test_check_says_whether_a_backup_is_due_and_changes_nothing(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-22 09:00:00', 'UTC'));

        [$exit, $output] = $this->artisanRun('anvil:backup:catch-up', ['--check' => true]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('A catch-up backup is due.', $output);

        $this->assertDirectoryDoesNotExist($this->backupsFolder());
        $this->assertSame([], $this->runs());

        $this->travelTo(CarbonImmutable::parse('2026-10-22 01:00:00', 'UTC'));

        [$exit, $output] = $this->artisanRun('anvil:backup:catch-up', ['--check' => true]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Nothing to catch up.', $output);
        $this->assertStringContainsString('has not come yet', $output);
    }

    // What a catch-up does afterwards -----------------------------------------------------------------

    public function test_a_catch_up_cleans_up_old_backups_like_a_scheduled_one(): void
    {
        config(['anvil.backup.keep' => ['daily' => 2, 'weekly' => 0, 'monthly' => 0]]);

        $this->assertSame(0, $this->daily('2026-10-20 02:30:00'));
        $this->assertSame(0, $this->daily('2026-10-21 02:30:00'));
        $this->assertCount(2, $this->backupNames());

        [$exit, $output] = $this->check('2026-10-22 09:15:00', scheduled: false);

        $this->assertSame(0, $exit, $output);
        $this->assertSame(['anvil-books-backup-20261021-023000.anvilbak', 'anvil-books-backup-20261022-091500.anvilbak'], $this->backupNames());
        $this->assertStringContainsString('Old backups deleted', $output);
    }

    public function test_the_run_log_keeps_catch_ups_and_still_drops_a_kind_of_run_it_does_not_know(): void
    {
        $runs = app(BackupRuns::class);
        $good = ['at' => '2026-10-22T09:15:00Z', 'trigger' => 'catch-up', 'status' => 'verified', 'file' => 'anvil-books-backup-20261022-091500.anvilbak', 'bytes' => 100, 'error' => null];

        $runs->record($good);
        $runs->record([...$good, 'trigger' => 'cron']);
        $runs->record([...$good, 'trigger' => 'Catch-up']);
        $runs->record([...$good, 'trigger' => 'catch_up']);

        $this->assertSame([$good], $runs->all());
    }

    public function test_the_run_log_and_the_files_hold_no_key(): void
    {
        $key = file_get_contents(app(KeySource::class)->defaultKeyFilePath());
        [, $output] = $this->check('2026-10-22 09:15:00', scheduled: false);
        $keyText = trim(substr($key, (int) strrpos($key, ':') + 1));
        $this->assertStringNotContainsString($keyText, $output);
        $this->assertStringNotContainsString('anvil-backup-key', $output);

        $log = (string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.BackupFormat::RUNS_FILE);

        $this->assertStringContainsString('catch-up', $log);
        $this->assertStringNotContainsString('anvil-backup-key', $log);
        $this->assertStringNotContainsString($keyText, $log);
    }

    // Days, one after another ----------------------------------------------------------------------------

    public function test_a_computer_that_stays_on_has_one_backup_a_day_and_never_a_catch_up(): void
    {
        // Four days, with the scheduler running every hour: the daily backup at 02:30 and the check at the top of each hour.
        foreach (range(0, 3) as $day) {
            $date = CarbonImmutable::parse('2026-10-20', 'UTC')->addDays($day)->format('Y-m-d');

            foreach (range(0, 23) as $hour) {
                if ($hour === 2) {
                    $this->assertSame(0, $this->daily($date.' 02:30:00'));
                }

                [$exit, $output] = $this->check(sprintf('%s %02d:00:00', $date, $hour));
                $this->assertSame(0, $exit, "{$date} {$hour}:00 {$output}");
            }
        }

        $this->assertCount(4, $this->backupNames());
        $this->assertSame(['scheduled', 'scheduled', 'scheduled', 'scheduled'], $this->triggers());
    }

    public function test_a_computer_that_is_off_at_night_gets_a_backup_every_day(): void
    {
        // Day 1: on at 02:30. Day 2: off at 02:30, switched on at 09:15, then on all day. Day 3: on at 02:30.
        // Day 4: off until 23:50. The checks run at the top of each hour while the computer is on.
        $this->assertSame(0, $this->daily('2026-10-20 02:30:00'));

        $this->check('2026-10-21 09:15:00');

        foreach (range(10, 23) as $hour) {
            $this->check(sprintf('2026-10-21 %02d:00:00', $hour));
        }

        $this->assertSame(0, $this->daily('2026-10-22 02:30:00'));
        $this->check('2026-10-22 03:00:00');

        $this->check('2026-10-23 23:50:00');

        $this->assertSame(['catch-up', 'scheduled', 'catch-up', 'scheduled'], $this->triggers());
        $this->assertSame([
            'anvil-books-backup-20261020-023000.anvilbak',
            'anvil-books-backup-20261021-091500.anvilbak',
            'anvil-books-backup-20261022-023000.anvilbak',
            'anvil-books-backup-20261023-235000.anvilbak',
        ], $this->backupNames());
    }
}
