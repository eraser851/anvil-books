<?php

namespace Tests\Feature\Update;

use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Backup\BackupRuns;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\BackupStore;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\Update\UpdateBusyException;
use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdateHelper;
use Anvil\Platform\Update\UpdateService;
use Anvil\Platform\Update\UpdateState;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MakesUpdates;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * After an update is prepared: the check the helper makes before it stops
 * anything, the backup just before the update, how an update's end is recorded,
 * throwing a prepared update away, and starting the helper. The helper itself is
 * the launchers' (packages/platform/desktop) and is tried in the desktop trial; here it is a
 * stand-in that records what it was asked to do.
 */
class UpdateLifecycleTest extends TestCase
{
    use MakesBackups;
    use MakesUpdates;
    use MovesAnInstall;
    use RunsOnEngines;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useKeyFile();
        $this->makeTransferTables();
        $this->fillInstall();
    }

    private function service(): UpdateService
    {
        return app(UpdateService::class);
    }

    private function prepared(string $version = '0.3.1'): array
    {
        return $this->service()->prepare($this->makePackage($version));
    }

    // ready() ----------------------------------------------------------------------------

    public function test_a_prepared_update_is_ready(): void
    {
        $record = $this->prepared();

        $this->assertSame($record, $this->service()->ready());
    }

    public function test_nothing_prepared_is_not_ready(): void
    {
        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('No update is prepared');

        $this->service()->ready();
    }

    public function test_an_unpacked_version_that_changed_or_went_is_not_ready(): void
    {
        $this->prepared();
        file_put_contents($this->stagingFolder().DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'RELEASE.json', '{"version":"0.3.9"}');

        try {
            $this->service()->ready();
            $this->fail('A changed unpacked version was ready.');
        } catch (UpdateException $exception) {
            $this->assertStringContainsString('missing or has changed', $exception->getMessage());
        }
    }

    public function test_an_update_prepared_for_another_version_is_not_ready(): void
    {
        $this->prepared();
        config(['anvil.version' => '0.3.0-rc.9']);

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('made for another version');

        $this->service()->ready();
    }

    // backup() ----------------------------------------------------------------------------

    public function test_the_backup_before_the_update_is_made_recorded_and_deletes_nothing(): void
    {
        // An old backup that the retention rules would delete after any scheduled backup.
        mkdir($this->backupsFolder(), 0700, true);
        $old = BackupFormat::fileName(CarbonImmutable::parse('2020-01-01 02:30:00', 'UTC'));
        file_put_contents($this->backupsFolder().DIRECTORY_SEPARATOR.$old, 'old');
        config(['anvil.backup.keep' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0]]);

        $this->prepared();
        $result = $this->service()->backup();

        $record = app(UpdateState::class)->read();
        $this->assertSame('backed-up', $record['state']);
        $this->assertSame($result->name, $record['backup_file']);
        $this->assertSame($result->path, $record['backup_path']);
        $this->assertNotNull($record['backed_up_at']);

        $run = app(BackupRuns::class)->last();
        $this->assertSame('update', $run['trigger']);
        $this->assertSame('verified', $run['status']);
        $this->assertContains($old, $this->backupNames(), 'The backup before an update deleted an old backup.');

        // It is a real backup of this install: it opens with the key, and its header names the version it can be restored by.
        $verified = app(BackupService::class)->verify($result->path, $this->secretFromKeyFile(app(KeySource::class)->defaultKeyFilePath()));
        $this->assertSame('0.3.0', $verified->header->appVersion);
        $this->assertArrayHasKey('aa_test_entries', $verified->tables);
    }

    public function test_no_backup_is_made_for_an_update_that_is_not_prepared(): void
    {
        try {
            $this->service()->backup();
            $this->fail('A backup was made for nothing.');
        } catch (UpdateException $exception) {
            $this->assertStringContainsString('No update is prepared', $exception->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->backupsFolder());
        $this->assertSame([], app(BackupRuns::class)->all());
    }

    public function test_a_backup_already_running_makes_the_update_wait(): void
    {
        $this->prepared();
        $store = app(BackupStore::class);
        $store->prepare();
        $lock = fopen($store->lockPath(), 'c');
        flock($lock, LOCK_EX);

        try {
            $this->expectException(UpdateBusyException::class);
            $this->service()->backup();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            $this->assertSame('prepared', app(UpdateState::class)->read()['state']);
        }
    }

    public function test_the_backup_before_the_last_update_survives_later_clean_ups(): void
    {
        config(['anvil.backup.keep' => ['daily' => 1, 'weekly' => 0, 'monthly' => 0]]);

        $this->travelTo(CarbonImmutable::parse('2026-10-20 09:00:00', 'UTC'));
        $this->prepared();
        $before = $this->service()->backup()->name;

        // Three days of scheduled backups, each followed by the usual clean-up.
        foreach (['2026-10-21 02:30:00', '2026-10-22 02:30:00', '2026-10-23 02:30:00'] as $day) {
            $this->travelTo(CarbonImmutable::parse($day, 'UTC'));
            app(BackupService::class)->backup('scheduled');
        }

        $names = $this->backupNames();
        $this->assertContains($before, $names, 'The clean-up deleted the backup made before the update.');
        $this->assertCount(2, $names, 'Only the newest and the one before the update should be left.');
    }

    // finish() ----------------------------------------------------------------------------

    public function test_an_installed_update_is_recorded_with_where_the_old_program_went(): void
    {
        $this->prepared();
        $this->service()->backup();

        $record = $this->service()->finish('installed');

        $this->assertSame('installed', $record['state']);
        $this->assertNull($record['reason']);
        $this->assertNotNull($record['finished_at']);
        $this->assertStringContainsString('Updated from 0.3.0 to 0.3.1', (string) $record['message']);
        $this->assertStringContainsString('.previous', (string) $record['message']);
        $this->assertStringContainsString((string) $record['backup_file'], (string) $record['message']);
    }

    public function test_a_rolled_back_update_says_what_happened_plainly(): void
    {
        $this->prepared();
        $this->service()->backup();

        $record = $this->service()->finish('rolled-back', 'start-failed');

        $this->assertSame('rolled-back', $record['state']);
        $this->assertSame('start-failed', $record['reason']);
        $this->assertStringContainsString('The update to 0.3.1 did not work.', (string) $record['message']);
        $this->assertStringContainsString('did not start', (string) $record['message']);
        $this->assertStringContainsString('Version 0.3.0 was put back', (string) $record['message']);
        $this->assertStringContainsString('restored from the backup made just before the update', (string) $record['message']);
        $this->assertStringContainsString('.failed', (string) $record['message']);
    }

    public function test_an_update_that_never_started_says_nothing_changed(): void
    {
        $this->prepared();

        $record = $this->service()->finish('not-installed', 'swap-failed');

        $this->assertStringContainsString('was not installed', (string) $record['message']);
        $this->assertStringContainsString('Nothing was changed: version 0.3.0 is still in use', (string) $record['message']);
        $this->assertStringContainsString('command prompt', (string) $record['message']);
    }

    public function test_an_undo_that_failed_points_at_the_backup_and_the_documentation(): void
    {
        $this->prepared();
        $backup = $this->service()->backup();

        $record = $this->service()->finish('rollback-failed', 'restore-failed');

        $this->assertStringContainsString($backup->path, (string) $record['message']);
        $this->assertStringContainsString('If an update cannot be undone', (string) $record['message']);
    }

    public function test_an_unknown_outcome_or_reason_is_refused(): void
    {
        $this->prepared();

        foreach ([['done', null], ['installed', 'because']] as [$outcome, $reason]) {
            try {
                $this->service()->finish($outcome, $reason);
                $this->fail('An unknown outcome or reason was recorded.');
            } catch (UpdateException) {
                $this->assertSame('prepared', app(UpdateState::class)->read()['state']);
            }
        }
    }

    public function test_finishing_with_no_update_is_refused(): void
    {
        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('no update to finish');

        $this->service()->finish('installed');
    }

    // discard() ----------------------------------------------------------------------------

    public function test_a_prepared_update_can_be_thrown_away(): void
    {
        $this->prepared();
        $install = $this->treeOf($this->installFolder());

        $this->service()->discard();

        $this->assertDirectoryDoesNotExist($this->stagingFolder());
        $this->assertSame($install, $this->treeOf($this->installFolder()));
        $this->assertSame('discarded', app(UpdateState::class)->read()['state']);

        $this->expectException(UpdateException::class);
        $this->service()->discard();
    }

    public function test_an_update_being_put_in_place_cannot_be_thrown_away(): void
    {
        $this->prepared();
        file_put_contents(app(UpdateState::class)->applyingPath(), '1');

        try {
            $this->service()->discard();
            $this->fail('An update at work was discarded.');
        } catch (UpdateException $exception) {
            $this->assertStringContainsString('right now', $exception->getMessage());
        }

        $this->assertDirectoryExists($this->stagingFolder());
    }

    // A record that names other folders -------------------------------------------------------

    /** A folder beside the program folder that has nothing to do with the update, with a file in it. */
    private function someoneElsesFolder(): string
    {
        $folder = $this->updateWork().DIRECTORY_SEPARATOR.'Family photos';
        mkdir($folder.DIRECTORY_SEPARATOR.'app', 0700, true);
        file_put_contents($folder.DIRECTORY_SEPARATOR.'keep.txt', 'not part of any update');

        // It even says it is the new version, as a made-up record's folder could.
        file_put_contents($folder.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'RELEASE.json', '{"version":"0.3.1"}');

        return $folder;
    }

    public function test_discarding_refuses_a_record_whose_unpacked_folder_is_not_the_program_folders_own(): void
    {
        $this->prepared();
        $other = $this->someoneElsesFolder();
        $before = $this->treeOf($other);
        app(UpdateState::class)->update(['staging_dir' => $other]);

        try {
            $this->service()->discard();
            $this->fail('A record that names another folder was used.');
        } catch (UpdateException $exception) {
            $this->assertStringContainsString('names a folder that is not this program folder', $exception->getMessage());
        }

        // The folder the record named is untouched, and so is the real unpacked version.
        $this->assertSame($before, $this->treeOf($other));
        $this->assertDirectoryExists($this->stagingFolder());
        $this->assertSame('prepared', app(UpdateState::class)->read()['state']);
    }

    /** @return array<string, array{string}> */
    public static function folderFields(): array
    {
        return ['the unpacked new version' => ['staging_dir'], 'the old program folder' => ['previous_dir']];
    }

    #[DataProvider('folderFields')]
    public function test_a_record_that_names_another_folder_is_not_ready_and_starts_no_helper(string $field): void
    {
        $this->prepared();
        $other = $this->someoneElsesFolder();
        $before = $this->treeOf($other);
        app(UpdateState::class)->update([$field => $other]);

        foreach (['ready', 'backup', 'startHelper'] as $step) {
            try {
                $this->service()->{$step}();
                $this->fail($step.'() used a record that names another folder.');
            } catch (UpdateException $exception) {
                $this->assertStringContainsString('names a folder that is not this program folder', $exception->getMessage(), $step);
            }
        }

        $this->assertCount(0, $this->helperCalls);
        $this->assertSame($before, $this->treeOf($other));
    }

    public function test_a_record_with_no_folders_in_it_is_refused_too(): void
    {
        $this->prepared();
        app(UpdateState::class)->update(['staging_dir' => null, 'previous_dir' => null]);

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('names a folder that is not this program folder');

        $this->service()->ready();
    }

    public function test_the_same_folders_written_another_way_are_accepted(): void
    {
        $record = $this->prepared();

        // A trailing separator, as a path typed by hand may have.
        app(UpdateState::class)->update(['staging_dir' => $record['staging_dir'].DIRECTORY_SEPARATOR]);

        $this->assertSame('prepared', $this->service()->ready()['state']);
    }

    public function test_after_a_refused_record_the_update_can_be_prepared_again(): void
    {
        $this->prepared();
        $other = $this->someoneElsesFolder();
        app(UpdateState::class)->update(['staging_dir' => $other]);

        $record = $this->prepared();

        $this->assertSame(realpath($this->stagingFolder()), realpath((string) $record['staging_dir']));
        $this->assertSame($record, $this->service()->ready());
        $this->assertFileExists($other.DIRECTORY_SEPARATOR.'keep.txt');
    }

    // startHelper() ----------------------------------------------------------------------------

    public function test_install_now_starts_the_helper_for_this_program_folder_and_port(): void
    {
        $this->prepared();

        $this->service()->startHelper();

        $this->assertCount(1, $this->helperCalls);
        [$platform, $installDir, $port, $workingDirectory] = $this->helperCalls[0];
        $this->assertSame('linux', $platform);
        $this->assertSame(realpath($this->installFolder()), realpath($installDir));
        $this->assertSame(48231, $port);
        $this->assertSame($this->dataDirectory(), $workingDirectory);
    }

    public function test_the_helper_is_not_started_without_a_ready_update_or_for_another_folder(): void
    {
        try {
            $this->service()->startHelper();
            $this->fail('The helper was started with nothing prepared.');
        } catch (UpdateException) {
            $this->assertCount(0, $this->helperCalls);
        }

        $this->prepared();
        config(['anvil.update.install_dir' => $this->updateWork()]);

        try {
            $this->service()->startHelper();
            $this->fail('The helper was started for another program folder.');
        } catch (UpdateException $exception) {
            $this->assertStringContainsString('another program folder', $exception->getMessage());
            $this->assertCount(0, $this->helperCalls);
        }
    }

    public function test_the_helpers_command_is_the_launchers_update_mode(): void
    {
        $helper = new UpdateHelper;

        $windows = $helper->command('windows', 'C:\\Programs\\Anvil Books', 48231);
        $this->assertStringEndsWith('powershell.exe', $windows[0]);
        $this->assertSame(['-File', 'C:\\Programs\\Anvil Books\\launcher.ps1', '-ApplyUpdate', '-Detach', '-Port', '48231'], array_slice($windows, 7));
        $this->assertContains('-NonInteractive', $windows);

        $this->assertSame(['/opt/anvil-books/anvil-books-run', '--apply-update', '--detach'], $helper->command('linux', '/opt/anvil-books/', null));
    }
}
