<?php

namespace Tests\Feature\Backup;

use Anvil\Platform\SettingsStore;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * What "php artisan anvil:backup:restore" says about the backup key after a
 * restore without --keep-key. It says the install has no key only when it has
 * none. An update's rollback restores into the same data folder, whose
 * backup.key stays (the desktop trial's forced failure showed the old line in the
 * launcher log, where it was false); there, and with a key the environment names,
 * it says that new backups go on with this install's key.
 */
class BackupRestoreKeyLineTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;

    private const NO_KEY_LINE = 'This install has no backup key yet';

    private const KEY_STAYS_LINE = 'New backups go on with this install\'s own backup key, as before the restore.';

    /** A backup of a filled install, sealed with the data folder's backup.key; then the database emptied. */
    private function aBackupThenAnEmptyDatabase(bool $keepKeyFile): string
    {
        $this->makeTransferTables();
        $this->fillInstall();
        $this->useKeyFile();

        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame(0, $exit, $output);

        $backup = $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0], 'the.anvilbak');
        $this->copyOut($this->keyPath(), 'saved.key');

        // As a rollback leaves it: a new, empty database, and the data folder with or without its key.
        $this->migrateFreshOnTheSelectedEngine();
        $this->makeTransferTables();
        $this->clearDataFolder($keepKeyFile ? ['backup.key'] : []);
        app(SettingsStore::class)->write(['database' => $this->ownDatabaseSection()]);

        return $backup;
    }

    private function keyPath(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key';
    }

    public function test_a_restore_into_a_data_folder_that_keeps_its_key_says_new_backups_go_on_with_it(): void
    {
        $backup = $this->aBackupThenAnEmptyDatabase(keepKeyFile: true);
        $key = (string) file_get_contents($this->keyPath());

        // The rollback's own command: the backup and the key file of the same data folder.
        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $this->keyPath()]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString(self::KEY_STAYS_LINE, $output);
        $this->assertStringNotContainsString(self::NO_KEY_LINE, $output);
        $this->assertSame($key, file_get_contents($this->keyPath()));

        // And it does: the next backup is made with that key.
        [$exit, $output] = $this->artisanRun('anvil:backup', ['--no-prune' => true]);
        $this->assertSame(0, $exit, $output);
    }

    public function test_a_key_named_by_the_environment_counts_as_this_installs_key(): void
    {
        $backup = $this->aBackupThenAnEmptyDatabase(keepKeyFile: false);
        config(['anvil.backup.key_file' => $this->scratch().DIRECTORY_SEPARATOR.'saved.key']);

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString(self::KEY_STAYS_LINE, $output);
        $this->assertStringNotContainsString(self::NO_KEY_LINE, $output);
        $this->assertFileDoesNotExist($this->keyPath());
    }

    public function test_a_restore_into_an_install_with_no_key_still_says_it_has_none(): void
    {
        $backup = $this->aBackupThenAnEmptyDatabase(keepKeyFile: false);

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $backup, '--key-file' => $this->scratch().DIRECTORY_SEPARATOR.'saved.key']);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString(self::NO_KEY_LINE, $output);
        $this->assertStringNotContainsString(self::KEY_STAYS_LINE, $output);
        $this->assertFileDoesNotExist($this->keyPath());
    }
}
