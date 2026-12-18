<?php

namespace Tests\Feature\Backup;

use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\BackupRuns;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\BackupStore;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\InstallState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use ReflectionMethod;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * php artisan anvil:backup, anvil:backup:key and anvil:backup:verify, and what
 * they leave behind: the file, its mode, the run log, and nothing else.
 */
class BackupCommandsTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;

    private function filledInstall(): void
    {
        $this->makeTransferTables();
        $this->fillInstall();
    }

    /** @return list<array{at: string, trigger: string, status: string, file: string|null, bytes: int|null, error: string|null}> */
    private function runs(): array
    {
        return app(BackupRuns::class)->all();
    }

    /** A file that looks like a backup made at this time, for retention to look at. */
    private function fakeBackup(string $time, string $contents = 'old backup'): string
    {
        $folder = $this->backupsFolder();

        if (! is_dir($folder)) {
            mkdir($folder, 0700, true);
        }

        $name = BackupFormat::fileName(CarbonImmutable::parse($time, 'UTC'));
        file_put_contents($folder.DIRECTORY_SEPARATOR.$name, $contents);

        return $name;
    }

    // anvil:backup ------------------------------------------------------------------

    public function test_a_backup_is_made_in_the_backups_folder_and_the_command_says_what_it_did(): void
    {
        $this->useKeyFile();
        $this->filledInstall();
        $this->travelTo(CarbonImmutable::parse('2026-10-22 02:30:05', 'UTC'));

        [$exit, $output] = $this->artisanRun('anvil:backup');

        $this->assertSame(0, $exit, $output);
        $this->assertSame(['anvil-books-backup-20261022-023005.anvilbak'], $this->backupNames());

        $this->assertStringContainsString('Backup made and checked', $output);
        $this->assertStringContainsString('anvil-books-backup-20261022-023005.anvilbak', $output);
        $this->assertStringContainsString('17 in '.$this->exportedTableCount().' tables', $output);
        $this->assertStringContainsString('a key file', $output);
        $this->assertStringContainsString('Keep a copy of the key somewhere other than this computer', $output);
        $this->assertStringContainsString($this->backupsFolder().DIRECTORY_SEPARATOR.'anvil-books-backup-20261022-023005.anvilbak', $output);
    }

    public function test_the_file_and_the_folder_are_private_and_nothing_else_is_left_behind(): void
    {
        $this->useKeyFile();
        $this->filledInstall();

        $this->artisanRun('anvil:backup');

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame(0700, fileperms($this->backupsFolder()) & 0777);
            $this->assertSame(0600, fileperms($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]) & 0777);
        }

        $visible = array_values(array_diff(scandir($this->backupsFolder()) ?: [], ['.', '..', '.anvil-backup.lock']));
        $this->assertSame($this->backupNames(), $visible, 'only the backup is in the folder: no temporary file, no decrypted archive');
        $this->assertSame([], $this->workFilesLeft());

        // The unsealed files were made in a private folder of their own, and are gone.
        $this->assertDirectoryExists($this->scratchFolder());

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame(0700, fileperms($this->scratchFolder()) & 0777);
        }
    }

    public function test_the_run_is_recorded_with_its_time_file_size_and_whether_it_was_checked(): void
    {
        $this->useKeyFile();
        $this->filledInstall();
        $this->travelTo(CarbonImmutable::parse('2026-10-22 02:30:05', 'UTC'));

        $this->artisanRun('anvil:backup');

        $runs = $this->runs();
        $this->assertCount(1, $runs);
        $this->assertSame('2026-10-22T02:30:05Z', $runs[0]['at']);
        $this->assertSame('command', $runs[0]['trigger']);
        $this->assertSame('verified', $runs[0]['status']);
        $this->assertSame($this->backupNames()[0], $runs[0]['file']);
        $this->assertSame(filesize($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]), $runs[0]['bytes']);
        $this->assertNull($runs[0]['error']);

        // The record is a file in the data folder, not a table: it is not part of the books.
        $this->assertFileExists($this->dataDirectory().DIRECTORY_SEPARATOR.'backup-runs.json');
    }

    public function test_the_run_log_is_not_part_of_what_is_backed_up(): void
    {
        $this->useKeyFile();
        $this->filledInstall();

        $this->artisanRun('anvil:backup');

        $this->assertNotEmpty($this->runs());
        $this->assertStringNotContainsString('backup-runs', (string) file_get_contents($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0]));
    }

    public function test_the_check_after_making_can_be_switched_off_and_the_run_says_it_was_not_checked(): void
    {
        $this->useKeyFile();
        $this->filledInstall();
        config(['anvil.backup.verify' => false]);

        [$exit, $output] = $this->artisanRun('anvil:backup');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('but not checked', $output);
        $this->assertSame('made', $this->runs()[0]['status']);
    }

    public function test_two_backups_in_one_second_get_two_names(): void
    {
        $this->useKeyFile();
        $this->filledInstall();
        $this->travelTo(CarbonImmutable::parse('2026-10-22 02:30:05', 'UTC'));

        // Retention would keep only the newest of the day, so it is left out of this one.
        foreach ([1, 2, 3] as $ignored) {
            $this->artisanRun('anvil:backup', ['--no-prune' => true]);
        }

        $this->assertSame([
            'anvil-books-backup-20261022-023005-2.anvilbak',
            'anvil-books-backup-20261022-023005-3.anvilbak',
            'anvil-books-backup-20261022-023005.anvilbak',
        ], $this->backupNames());
    }

    public function test_without_a_key_nothing_is_made_and_the_failure_is_recorded_in_words(): void
    {
        $this->filledInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('No backup key is set', $output);
        $this->assertStringContainsString('php artisan anvil:backup:key', $output);
        $this->assertSame([], is_dir($this->backupsFolder()) ? $this->backupNames() : []);

        $runs = $this->runs();
        $this->assertCount(1, $runs);
        $this->assertSame('failed', $runs[0]['status']);
        $this->assertNull($runs[0]['file']);
        $this->assertStringContainsString('No backup key is set', (string) $runs[0]['error']);
    }

    public function test_a_passphrase_that_is_too_short_stops_the_backup_and_is_not_repeated(): void
    {
        $this->filledInstall();
        config(['anvil.backup.passphrase' => 'too short']);

        [$exit, $output] = $this->artisanRun('anvil:backup');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('too short', $output);
        $this->assertStringNotContainsString('"too short"', $output);
        $this->assertStringNotContainsString('too short"', (string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'backup-runs.json'));
    }

    public function test_a_setup_that_has_not_finished_has_nothing_to_back_up(): void
    {
        $this->useKeyFile();
        unlink(app(InstallState::class)->path());

        [$exit, $output] = $this->artisanRun('anvil:backup');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Setup has not finished', $output);
        $this->assertSame([], $this->runs(), 'not a failed backup: there was nothing to back up');
        $this->assertDirectoryDoesNotExist($this->backupsFolder());
    }

    public function test_the_scheduler_run_before_setup_has_finished_is_quiet_and_successful(): void
    {
        unlink(app(InstallState::class)->path());

        [$exit, $output] = $this->artisanRun('anvil:backup', ['--scheduled' => true]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Setup has not finished', $output);
        $this->assertSame([], $this->runs());
    }

    public function test_a_scheduled_run_is_recorded_as_scheduled_and_a_failed_one_exits_with_an_error(): void
    {
        $this->useKeyFile();
        $this->filledInstall();

        [$exit] = $this->artisanRun('anvil:backup', ['--scheduled' => true]);
        $this->assertSame(0, $exit);
        $this->assertSame('scheduled', $this->runs()[0]['trigger']);

        unlink(app(KeySource::class)->defaultKeyFilePath());

        [$exit] = $this->artisanRun('anvil:backup', ['--scheduled' => true]);
        $this->assertSame(1, $exit, 'cron and the desktop scheduler need a failure to be a failure');
        $this->assertSame('failed', $this->runs()[0]['status']);
        $this->assertSame('scheduled', $this->runs()[0]['trigger']);
    }

    public function test_a_failure_in_the_middle_leaves_no_file_no_temporary_files_and_an_older_backup_alone(): void
    {
        $this->useKeyFile();
        $this->filledInstall();

        $this->travelTo(CarbonImmutable::parse('2026-10-21 02:30:00', 'UTC'));
        $this->artisanRun('anvil:backup');
        $first = $this->backupNames();
        $firstHash = sha1_file($this->backupsFolder().DIRECTORY_SEPARATOR.$first[0]);

        // The export refuses a settings file it cannot read, after the backup has started.
        file_put_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'settings.json', '{ damaged');
        $this->travelTo(CarbonImmutable::parse('2026-10-22 02:30:00', 'UTC'));

        [$exit, $output] = $this->artisanRun('anvil:backup');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('settings file in the data folder could not be read', $output);
        $this->assertSame($first, $this->backupNames(), 'a failed backup was given a name');
        $this->assertSame($firstHash, sha1_file($this->backupsFolder().DIRECTORY_SEPARATOR.$first[0]));
        $this->assertSame([], $this->workFilesLeft(), 'a failed backup left temporary files');

        $runs = $this->runs();
        $this->assertSame(['failed', 'verified'], array_column($runs, 'status'));
        $this->assertStringContainsString('settings file in the data folder could not be read', (string) $runs[0]['error']);
    }

    public function test_an_error_that_is_not_ours_is_explained_by_its_kind_only_and_its_text_is_not_logged(): void
    {
        Log::spy();

        $explain = new ReflectionMethod(BackupService::class, 'explain');
        $message = $explain->invoke(app(BackupService::class), new PDOException("SQLSTATE[HY000] [1045] Access denied for user 'secret_user'@'secret-host.example.test'", 1045));

        $this->assertSame('The backup failed with an unexpected error (PDOException) and was undone. The application log has the kind of error.', $message);
        $this->assertStringNotContainsString('secret_user', $message);
        $this->assertStringNotContainsString('secret-host', $message);

        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $text, array $context): bool => $context === ['error' => PDOException::class, 'code' => '1045'] && ! str_contains($text, 'secret')
        );

        // Our own errors are plain sentences and are passed on as they are.
        $own = $explain->invoke(app(BackupService::class), new BackupException('A plain sentence.'));
        $this->assertSame('A plain sentence.', $own);
    }

    public function test_two_backups_cannot_run_at_once_and_the_one_that_waits_is_not_a_failure(): void
    {
        $this->useKeyFile();
        $this->filledInstall();
        mkdir($this->backupsFolder(), 0700, true);

        $holder = fopen($this->backupsFolder().DIRECTORY_SEPARATOR.'.anvil-backup.lock', 'c');
        $this->assertTrue(flock($holder, LOCK_EX | LOCK_NB));

        [$exit, $output] = $this->artisanRun('anvil:backup');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Another backup or restore is running right now', $output);
        $this->assertSame([], $this->backupNames());
        $this->assertSame([], $this->runs(), 'the run that holds the lock records itself; a waiting one adds nothing');

        // A scheduled run that finds one running has nothing to add: it ends normally, and says so.
        [$exit, $output] = $this->artisanRun('anvil:backup', ['--scheduled' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('so this one did not start', $output);
        $this->assertSame([], $this->backupNames());
        $this->assertSame([], $this->runs());

        flock($holder, LOCK_UN);
        fclose($holder);

        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame(0, $exit, $output);
    }

    public function test_a_backups_folder_inside_public_is_refused_and_nothing_is_written_there(): void
    {
        $this->useKeyFile();
        $this->filledInstall();

        foreach ([public_path('backups-test'), public_path(), public_path('a'.DIRECTORY_SEPARATOR.'b')] as $folder) {
            config(['anvil.backup.directory' => $folder]);

            [$exit, $output] = $this->artisanRun('anvil:backup');

            $this->assertSame(1, $exit, $folder);
            $this->assertStringContainsString('inside the public folder', $output);
        }

        $this->assertDirectoryDoesNotExist(public_path('backups-test'));
        $this->assertDirectoryDoesNotExist(public_path('a'));
        $this->assertSame([], glob(public_path('*.anvilbak')) ?: []);
        $this->assertSame([], glob(public_path('.anvil-*')) ?: []);
    }

    public function test_a_backups_folder_that_is_not_a_full_path_is_refused(): void
    {
        $this->useKeyFile();
        $this->filledInstall();

        foreach (['backups', './backups', '../backups', 'drive/backups'] as $folder) {
            config(['anvil.backup.directory' => $folder]);

            [$exit, $output] = $this->artisanRun('anvil:backup');

            $this->assertSame(1, $exit, $folder);
            $this->assertStringContainsString('ANVIL_BACKUP_DIR must be a full path', $output);
        }

        $this->assertSame([], app(BackupStore::class)->list());
        $this->assertDirectoryDoesNotExist(base_path('backups'));
    }

    public function test_yes_or_no_settings_switch_off_only_on_a_clear_no(): void
    {
        foreach ([[true, true], ['true', true], ['1', true], ['yes', true], [null, true], ['', true], ['maybe', true], [false, false], ['false', false], ['0', false], ['no', false], ['off', false]] as [$setting, $expected]) {
            config(['anvil.backup.verify' => $setting, 'anvil.backup.prune' => $setting]);

            $this->assertSame($expected, BackupFormat::flag('verify', true), var_export($setting, true));
            $this->assertSame($expected, BackupFormat::flag('prune', true));
        }

        config(['anvil.backup.verify' => null]);
        $this->assertFalse(BackupFormat::flag('verify', false), 'the default is the default');
    }

    public function test_the_backups_folder_can_be_somewhere_else(): void
    {
        $this->useKeyFile();
        $this->filledInstall();

        $elsewhere = $this->scratch().DIRECTORY_SEPARATOR.'drive'.DIRECTORY_SEPARATOR.'backups';
        config(['anvil.backup.directory' => $elsewhere]);

        [$exit, $output] = $this->artisanRun('anvil:backup');

        $this->assertSame(0, $exit, $output);
        $this->assertCount(1, glob($elsewhere.DIRECTORY_SEPARATOR.'*.anvilbak') ?: []);
        $this->assertDirectoryDoesNotExist($this->backupsFolder());
    }

    public function test_leftovers_of_a_backup_that_died_are_swept_up_from_both_folders_but_nothing_else(): void
    {
        $this->useKeyFile();
        $this->filledInstall();

        mkdir($this->backupsFolder(), 0700, true);
        mkdir($this->scratchFolder(), 0700, true);
        $folder = $this->backupsFolder();
        $scratch = $this->scratchFolder();

        $oldSealed = $folder.DIRECTORY_SEPARATOR.'.anvil-backup-0123456789abcdef.tmp';
        $freshSealed = $folder.DIRECTORY_SEPARATOR.'.anvil-backup-fedcba9876543210.tmp';
        $oldArchive = $scratch.DIRECTORY_SEPARATOR.'.anvil-backup-0123456789abcdef.archive';
        $oldTable = $scratch.DIRECTORY_SEPARATOR.'.anvil-export-0123456789abcdef.table';
        $freshArchive = $scratch.DIRECTORY_SEPARATOR.'.anvil-backup-fedcba9876543210.archive';
        $other = $folder.DIRECTORY_SEPARATOR.'.hidden-notes';
        $otherScratch = $scratch.DIRECTORY_SEPARATOR.'notes.txt';
        $oldBackup = $this->fakeBackup('2026-10-01 02:30:00');

        foreach ([$oldSealed, $freshSealed, $oldArchive, $oldTable, $freshArchive, $other, $otherScratch] as $path) {
            file_put_contents($path, 'x');
        }

        foreach ([$oldSealed, $oldArchive, $oldTable, $other, $otherScratch] as $path) {
            touch($path, time() - 7200);
        }

        $this->artisanRun('anvil:backup', ['--no-prune' => true]);

        foreach ([$oldSealed, $oldArchive, $oldTable] as $path) {
            $this->assertFileDoesNotExist($path, 'a leftover older than an hour is deleted');
        }

        $this->assertFileExists($freshSealed, 'a recent one may belong to a backup that is still running');
        $this->assertFileExists($freshArchive);
        $this->assertFileExists($other);
        $this->assertFileExists($otherScratch);
        $this->assertFileExists($folder.DIRECTORY_SEPARATOR.$oldBackup, 'a backup is never swept up');
    }

    public function test_nothing_in_the_clear_is_ever_put_in_the_backups_folder_while_a_backup_is_made(): void
    {
        $this->useKeyFile();
        $this->filledInstall();

        $inTheBackupsFolder = [];
        $inTheScratchFolder = [];

        // Every query the export makes is a moment to look at both folders.
        DB::listen(function () use (&$inTheBackupsFolder, &$inTheScratchFolder): void {
            // (The hidden lock file ".anvil-backup.lock" belongs there; the temporary files of a sealed backup too, which are sealed.)
            foreach (array_merge(glob($this->backupsFolder().DIRECTORY_SEPARATOR.'.anvil-export-*') ?: [], glob($this->backupsFolder().DIRECTORY_SEPARATOR.'.anvil-backup-*.archive') ?: []) as $path) {
                $inTheBackupsFolder[basename($path)] = true;
            }

            foreach (glob($this->scratchFolder().DIRECTORY_SEPARATOR.'.anvil-*') ?: [] as $path) {
                $inTheScratchFolder[basename($path)] = true;
            }
        });

        [$exit, $output] = $this->artisanRun('anvil:backup');

        $this->assertSame(0, $exit, $output);
        $this->assertNotSame([], $inTheScratchFolder, 'the export was not seen at work: the test proves nothing');
        $this->assertSame([], array_keys($inTheBackupsFolder), 'something was put in the backups folder while the export ran');
        $this->assertSame([], $this->workFilesLeft());
    }

    public function test_a_check_never_touches_the_backups_folder_because_its_decrypted_archive_goes_in_the_scratch_folder(): void
    {
        $this->useKeyFile();
        $this->filledInstall();
        $result = $this->makeBackup();
        $copy = $this->copyOut($result->path);

        // Point the backups folder at a regular file, where no folder can be made: a check has no need of it.
        $notAFolder = $this->scratch().DIRECTORY_SEPARATOR.'not-a-folder';
        file_put_contents($notAFolder, 'a file');
        config(['anvil.backup.directory' => $notAFolder]);

        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $copy]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame('a file', file_get_contents($notAFolder));
        $this->assertSame([], glob($this->scratchFolder().DIRECTORY_SEPARATOR.'.anvil-*') ?: [], 'the decrypted archive is gone');
    }

    // Old backups after a new one -----------------------------------------------------

    public function test_old_backups_are_deleted_by_the_retention_rules_after_a_good_backup(): void
    {
        $this->useKeyFile();
        $this->filledInstall();
        config(['anvil.backup.keep' => ['daily' => 2, 'weekly' => 0, 'monthly' => 0]]);
        $this->travelTo(CarbonImmutable::parse('2026-10-22 02:30:00', 'UTC'));

        $kept = $this->fakeBackup('2026-10-21 02:30:00');
        $gone = [$this->fakeBackup('2026-10-20 02:30:00'), $this->fakeBackup('2026-09-01 02:30:00')];
        $stranger = $this->backupsFolder().DIRECTORY_SEPARATOR.'holiday-photos.zip';
        file_put_contents($stranger, 'not ours');

        [$exit, $output] = $this->artisanRun('anvil:backup');

        $this->assertSame(0, $exit, $output);
        $this->assertSame([$kept, 'anvil-books-backup-20261022-023000.anvilbak'], $this->backupNames());
        $this->assertStringContainsString('Old backups deleted', $output);

        foreach ($gone as $name) {
            $this->assertFileDoesNotExist($this->backupsFolder().DIRECTORY_SEPARATOR.$name);
        }

        $this->assertFileExists($stranger, 'a file that is not named like a backup is never touched');
    }

    public function test_a_failed_backup_deletes_nothing(): void
    {
        $this->filledInstall();
        config(['anvil.backup.keep' => ['daily' => 1, 'weekly' => 0, 'monthly' => 0]]);

        $names = [$this->fakeBackup('2026-10-20 02:30:00'), $this->fakeBackup('2026-10-21 02:30:00')];

        [$exit] = $this->artisanRun('anvil:backup');

        $this->assertSame(1, $exit, 'no key is set');
        $this->assertSame($names, $this->backupNames());
    }

    public function test_no_prune_leaves_the_old_backups(): void
    {
        $this->useKeyFile();
        $this->filledInstall();
        config(['anvil.backup.keep' => ['daily' => 1, 'weekly' => 0, 'monthly' => 0]]);

        $this->fakeBackup('2026-10-01 02:30:00');
        $this->fakeBackup('2026-10-02 02:30:00');

        $this->artisanRun('anvil:backup', ['--no-prune' => true]);

        $this->assertCount(3, $this->backupNames());
    }

    public function test_pruning_can_be_switched_off_in_the_settings(): void
    {
        $this->useKeyFile();
        $this->filledInstall();
        config(['anvil.backup.keep' => ['daily' => 1, 'weekly' => 0, 'monthly' => 0], 'anvil.backup.prune' => false]);

        $this->fakeBackup('2026-10-01 02:30:00');
        $this->artisanRun('anvil:backup');

        $this->assertCount(2, $this->backupNames());
    }

    // anvil:backup:key -----------------------------------------------------------------

    public function test_the_key_command_makes_the_key_file_and_does_not_print_the_key(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:backup:key');

        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key';

        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($path);
        $this->assertStringContainsString($path, $output);
        $this->assertStringContainsString('Keep a copy of this file somewhere other than this computer', $output);

        $key = BackupKeyFile::read($path);
        $this->assertSame(32, strlen($key));
        $this->assertStringNotContainsString(base64_encode($key), $output);
        $this->assertStringNotContainsString(bin2hex($key), $output);
        $this->assertStringNotContainsString('anvil-backup-key:1:', $output);

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame(0600, fileperms($path) & 0777);
        }
    }

    public function test_the_key_command_never_replaces_a_key_and_never_makes_a_second_one(): void
    {
        $this->artisanRun('anvil:backup:key');
        $path = $this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key';
        $before = file_get_contents($path);

        [$exit, $output] = $this->artisanRun('anvil:backup:key');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('already set', $output);
        $this->assertStringContainsString('nothing was changed', $output);
        $this->assertSame($before, file_get_contents($path));
    }

    public function test_the_key_command_does_nothing_when_the_environment_names_a_key(): void
    {
        config(['anvil.backup.passphrase' => 'a passphrase from the environment']);

        [$exit, $output] = $this->artisanRun('anvil:backup:key');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('ANVIL_BACKUP_PASSPHRASE', $output);
        $this->assertFileDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key');
    }

    public function test_a_file_in_the_way_of_the_default_key_is_not_replaced(): void
    {
        // A directory where the key file would go.
        mkdir($this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key');

        [$exit] = $this->artisanRun('anvil:backup:key');

        $this->assertSame(1, $exit);
        $this->assertDirectoryExists($this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key');
    }

    // anvil:backup:verify ----------------------------------------------------------------

    public function test_verify_opens_the_backup_and_reports_what_is_in_it_without_changing_anything(): void
    {
        $this->useKeyFile();
        $this->filledInstall();
        $result = $this->makeBackup();

        $before = $this->stateOfInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $result->path]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('This backup is whole and every checksum in it matches: 17 rows in '.$this->exportedTableCount().' tables.', $output);
        $this->assertStringContainsString('aa_test_entries', $output);
        $this->assertStringContainsString('(none set)', $output);
        $this->assertStringNotContainsString('different version', $output);
        $this->assertSame($before, $this->stateOfInstall());
        $this->assertSame([], $this->workFilesLeft(), 'the decrypted archive is gone');
    }

    public function test_verify_works_on_a_backup_from_another_version_and_says_it_cannot_be_restored_here(): void
    {
        $this->useKeyFile();
        $this->filledInstall();
        config(['anvil.version' => '1.0.0']);
        $result = $this->makeBackup();

        config(['anvil.version' => '1.1.0']);

        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $result->path]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('1.0.0', $output);
        $this->assertStringContainsString('only the version that made it can restore it', $output);
    }

    public function test_verify_finds_a_backup_that_was_damaged_in_storage(): void
    {
        $this->useKeyFile();
        $this->filledInstall();
        $result = $this->makeBackup();

        $damaged = $this->changedCopy($result->path, fn (string $original): string => self::flipped($original, strlen($original) - 40));

        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $damaged]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('damaged', $output);
    }

    public function test_the_checksum_check_needs_no_key_and_finds_damage_and_cut_short_files(): void
    {
        $this->useKeyFile();
        $this->filledInstall();
        $result = $this->makeBackup();

        // A computer that has the backups but never the key.
        $copy = $this->copyOut($result->path);
        unlink(app(KeySource::class)->defaultKeyFilePath());

        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $copy, '--checksum-only' => true]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('This backup file is whole', $output);
        $this->assertStringContainsString('a key file', $output);
        $this->assertStringContainsString('The key was not used and nothing inside was opened', $output);

        $size = filesize($copy);
        $original = (string) file_get_contents($copy);

        foreach ([
            'a changed byte in the sealed data' => self::flipped($original, intdiv($size, 2)),
            'a file cut short' => substr($original, 0, $size - 100),
            'bytes added' => $original.'more',
        ] as $what => $bytes) {
            $damaged = $this->scratch().DIRECTORY_SEPARATOR.bin2hex(random_bytes(3)).'.anvilbak';
            file_put_contents($damaged, $bytes);

            [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $damaged, '--checksum-only' => true]);

            $this->assertSame(1, $exit, $what);
            $this->assertStringNotContainsString('is whole', $output, $what);
        }

        $notABackup = $this->scratch().DIRECTORY_SEPARATOR.'notes.txt';
        file_put_contents($notABackup, 'hello');
        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $notABackup, '--checksum-only' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('not an Anvil backup', $output);
    }

    public function test_verify_names_a_file_that_does_not_exist(): void
    {
        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $this->scratch().DIRECTORY_SEPARATOR.'nothing.anvilbak']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('could not be found', $output);
    }

    // The run log ------------------------------------------------------------------------

    public function test_the_run_log_keeps_the_last_sixty_runs_newest_first(): void
    {
        $runs = app(BackupRuns::class);

        for ($i = 0; $i < 70; $i++) {
            $runs->record(['at' => CarbonImmutable::parse('2026-10-01 00:00:00', 'UTC')->addMinutes($i)->format('Y-m-d\TH:i:s\Z'), 'trigger' => 'scheduled', 'status' => 'failed', 'file' => null, 'bytes' => null, 'error' => 'run '.$i]);
        }

        $all = $runs->all();

        $this->assertCount(60, $all);
        $this->assertSame('run 69', $all[0]['error']);
        $this->assertSame('run 10', $all[59]['error']);
    }

    public function test_the_last_success_skips_failures(): void
    {
        $runs = app(BackupRuns::class);
        $name = BackupFormat::fileName(CarbonImmutable::parse('2026-10-20 02:30:00', 'UTC'));

        $runs->record(['at' => '2026-10-20T02:30:00Z', 'trigger' => 'scheduled', 'status' => 'verified', 'file' => $name, 'bytes' => 100, 'error' => null]);
        $runs->record(['at' => '2026-10-21T02:30:00Z', 'trigger' => 'scheduled', 'status' => 'failed', 'file' => null, 'bytes' => null, 'error' => 'no']);

        $this->assertSame('failed', $runs->last()['status']);
        $this->assertSame($name, $runs->lastSuccess()['file']);
    }

    public function test_a_damaged_or_foreign_run_log_reads_as_nothing_and_unknown_fields_are_dropped(): void
    {
        $path = app(BackupRuns::class)->path();

        foreach (['', '{', 'null', '"text"', '{"a":1}', str_repeat('x', 300000)] as $contents) {
            file_put_contents($path, $contents);
            $this->assertSame([], app(BackupRuns::class)->all());
        }

        file_put_contents($path, json_encode([
            ['at' => '2026-10-20T02:30:00Z', 'trigger' => 'scheduled', 'status' => 'verified', 'file' => '../../etc/passwd', 'bytes' => -5, 'error' => null, 'extra' => 'x'],
            ['at' => 'yesterday', 'trigger' => 'scheduled', 'status' => 'verified'],
            ['at' => '2026-10-20T02:30:00Z', 'trigger' => 'hacker', 'status' => 'verified'],
            ['at' => '2026-10-20T02:30:00Z', 'trigger' => 'manual', 'status' => 'failed', 'file' => null, 'bytes' => null, 'error' => str_repeat('e', 900)],
        ]));

        $runs = app(BackupRuns::class)->all();

        $this->assertCount(2, $runs);
        $this->assertNull($runs[0]['file'], 'a file name that is not a backup name is dropped');
        $this->assertNull($runs[0]['bytes']);
        $this->assertSame(['at', 'trigger', 'status', 'file', 'bytes', 'error'], array_keys($runs[0]));
        $this->assertSame(500, mb_strlen((string) $runs[1]['error']));
    }

    public function test_a_time_that_is_not_a_real_time_is_dropped_and_cannot_break_the_page(): void
    {
        file_put_contents(app(BackupRuns::class)->path(), json_encode([
            ['at' => '2026-13-45T25:61:61Z', 'trigger' => 'scheduled', 'status' => 'failed', 'file' => null, 'bytes' => null, 'error' => 'impossible'],
            ['at' => '2026-02-30T02:30:00Z', 'trigger' => 'scheduled', 'status' => 'failed', 'file' => null, 'bytes' => null, 'error' => 'no such day'],
            ['at' => '2026-10-21T02:30:00Z', 'trigger' => 'scheduled', 'status' => 'failed', 'file' => null, 'bytes' => null, 'error' => 'fine'],
        ]));

        $runs = app(BackupRuns::class)->all();

        $this->assertCount(1, $runs);
        $this->assertSame('fine', $runs[0]['error']);
    }

    public function test_sizes_are_written_for_people_without_the_intl_extension(): void
    {
        foreach ([[0, '0 bytes'], [1, '1 byte'], [1023, '1023 bytes'], [1024, '1 KB'], [1500, '1.5 KB'], [2332, '2.3 KB'], [10240, '10 KB'], [15000, '15 KB'], [1048576, '1 MB'], [5 * 1048576 + 300000, '5.3 MB'], [3 * 1073741824, '3 GB'], [2 * 1099511627776, '2 TB'], [5000 * 1099511627776, '5000 TB']] as [$bytes, $expected]) {
            $this->assertSame($expected, BackupFormat::size($bytes), (string) $bytes);
        }
    }

    public function test_the_run_log_is_private_to_its_owner(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows has no file modes. The data folder is protected by its own permissions there.');
        }

        $this->useKeyFile();
        $this->filledInstall();
        $this->artisanRun('anvil:backup');

        $this->assertSame(0600, fileperms($this->dataDirectory().DIRECTORY_SEPARATOR.'backup-runs.json') & 0777);
    }
}
