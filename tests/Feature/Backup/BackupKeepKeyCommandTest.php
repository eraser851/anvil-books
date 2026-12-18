<?php

namespace Tests\Feature\Backup;

use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\InstallState;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RunsOnEngines;
use Tests\Support\MakesBackups;
use Tests\Support\MovesAnInstall;
use Tests\TestCase;

/**
 * "php artisan anvil:backup:restore --keep-key": after a restore, keep the key
 * file that opened the backup as this install's backup key, so the restored
 * install goes on making backups with the key the person already has.
 *
 * It is off unless asked for, works with a key file only, and is refused before
 * anything is restored when it cannot be done. The restore page on the setup
 * wizard has the same choice (see InstallRestoreTest).
 */
class BackupKeepKeyCommandTest extends TestCase
{
    use MakesBackups;
    use MovesAnInstall;
    use RunsOnEngines;

    /**
     * A backup of a filled install with a key file, and a saved copy of that key file;
     * then a new, empty install (no key, no data).
     *
     * @return array{backup: string, key: string, rows: array}
     */
    private function aBackupAndANewInstall(bool $withPassphrase = false): array
    {
        $this->makeTransferTables();
        $this->fillInstall();
        $rows = $this->snapshot();

        if ($withPassphrase) {
            $this->usePassphrase();
        } else {
            $this->useKeyFile();
        }

        [$exit, $output] = $this->artisanRun('anvil:backup');
        $this->assertSame(0, $exit, $output);

        $backup = $this->copyOut($this->backupsFolder().DIRECTORY_SEPARATOR.$this->backupNames()[0], 'the.anvilbak');
        $key = $withPassphrase ? $this->scratch().DIRECTORY_SEPARATOR.'phrase.txt' : $this->copyOut($this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key', 'saved.key');

        if ($withPassphrase) {
            file_put_contents($key, self::BACKUP_PASSPHRASE);
        }

        $this->wipeInstall();
        config(['anvil.backup.passphrase' => null]);

        return ['backup' => $backup, 'key' => $key, 'rows' => $rows];
    }

    private function keptKeyPath(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'backup.key';
    }

    /** Nothing was restored and nothing was written: the database is empty, the data folder has no key. */
    private function assertNothingWasDone(): void
    {
        $this->assertSame(0, DB::table('users')->count());
        $this->assertFalse(app(InstallState::class)->isInstalled());
        $this->assertFileDoesNotExist($this->keptKeyPath());
        $this->assertFileDoesNotExist($this->dataDirectory().DIRECTORY_SEPARATOR.'backup-key.json');
        $this->assertSame([], $this->workFilesLeft());
    }

    public function test_keep_key_restores_and_keeps_the_key_file_as_the_installs_backup_key(): void
    {
        $made = $this->aBackupAndANewInstall();
        $original = BackupKeyFile::read($made['key']);

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $made['backup'], '--key-file' => $made['key'], '--keep-key' => true]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Restored 17 rows into '.$this->exportedTableCount().' tables.', $output);
        $this->assertStringContainsString('The key file was kept as the backup key of this install, so new backups are sealed with it.', $output);
        $this->assertStringContainsString('Keep your own copy of it somewhere other than this computer.', $output);
        $this->assertStringNotContainsString('has no backup key yet', $output);
        $this->assertSame($made['rows'], $this->snapshot());

        $this->assertSame(BackupKeyFile::contentsFor($original), file_get_contents($this->keptKeyPath()));

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame('0600', substr(sprintf('%o', fileperms($this->keptKeyPath())), -4));
        }

        $state = json_decode((string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'backup-key.json'), true, 4, JSON_THROW_ON_ERROR);
        $this->assertNotNull($state['kept_at']);
        $this->assertNull($state['saved_at']);

        // The install backs up again at once, and the key that was kept is the one that opens the backup.
        $this->assertTrue(app(KeySource::class)->describe()['set']);
        [$exit, $output] = $this->artisanRun('anvil:backup', ['--no-prune' => true]);
        $this->assertSame(0, $exit, $output);

        $names = $this->backupNames();
        $newest = $this->backupsFolder().DIRECTORY_SEPARATOR.end($names);
        [$exit, $output] = $this->artisanRun('anvil:backup:verify', ['file' => $newest, '--key-file' => $made['key']]);
        $this->assertSame(0, $exit, $output);
    }

    public function test_without_keep_key_nothing_is_kept_and_the_command_says_how_to_make_a_key(): void
    {
        $made = $this->aBackupAndANewInstall();

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $made['backup'], '--key-file' => $made['key']]);

        $this->assertSame(0, $exit, $output);
        $this->assertFileDoesNotExist($this->keptKeyPath());
        $this->assertStringContainsString('This install has no backup key yet', $output);
        $this->assertStringContainsString('anvil:backup:key', $output);
        $this->assertStringContainsString('--keep-key', $output);
    }

    public function test_keep_key_with_a_passphrase_is_refused_and_nothing_is_restored(): void
    {
        $made = $this->aBackupAndANewInstall(withPassphrase: true);

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $made['backup'], '--passphrase-file' => $made['key'], '--keep-key' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('A passphrase is never stored by this app', $output);
        $this->assertStringContainsString('Nothing was restored.', $output);
        $this->assertNothingWasDone();

        // Without the option the same command restores.
        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $made['backup'], '--passphrase-file' => $made['key']]);
        $this->assertSame(0, $exit, $output);
        $this->assertFileDoesNotExist($this->keptKeyPath());
    }

    public function test_keep_key_without_a_key_file_is_refused_even_when_the_install_could_open_the_backup_itself(): void
    {
        $made = $this->aBackupAndANewInstall();

        // This install is set up with the same key file by the environment, so the restore would not need --key-file.
        config(['anvil.backup.key_file' => $made['key']]);

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $made['backup'], '--keep-key' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--keep-key keeps the key file given with --key-file=PATH, and none was given. Nothing was restored.', $output);
        $this->assertSame(0, DB::table('users')->count());
        $this->assertFileDoesNotExist($this->keptKeyPath());
    }

    public function test_keep_key_when_the_install_already_has_a_key_is_refused_and_that_key_stays(): void
    {
        $made = $this->aBackupAndANewInstall();
        $own = $this->scratch().DIRECTORY_SEPARATOR.'own.key';
        BackupKeyFile::create($own);
        config(['anvil.backup.key_file' => $own]);
        $ownBytes = (string) file_get_contents($own);

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $made['backup'], '--key-file' => $made['key'], '--keep-key' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('This install already has a backup key', $output);
        $this->assertStringContainsString('Nothing was restored; run the command without --keep-key to restore anyway.', $output);
        $this->assertNothingWasDone();
        $this->assertSame($ownBytes, file_get_contents($own));
    }

    public function test_keep_key_never_replaces_a_key_file_that_is_in_the_data_folder(): void
    {
        $made = $this->aBackupAndANewInstall();
        $present = BackupKeyFile::newContents();
        file_put_contents($this->keptKeyPath(), $present);

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $made['backup'], '--key-file' => $made['key'], '--keep-key' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Nothing was restored', $output);
        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame($present, file_get_contents($this->keptKeyPath()));
    }

    public function test_keep_key_with_the_key_file_that_is_already_this_installs_key_is_refused(): void
    {
        $made = $this->aBackupAndANewInstall();
        copy($made['key'], $this->keptKeyPath());

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $made['backup'], '--key-file' => $this->keptKeyPath(), '--keep-key' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('already has a backup key', $output);
        $this->assertSame(0, DB::table('users')->count());
    }

    public function test_a_wrong_key_with_keep_key_restores_nothing_and_keeps_nothing(): void
    {
        $made = $this->aBackupAndANewInstall();
        $other = $this->scratch().DIRECTORY_SEPARATOR.'other.key';
        BackupKeyFile::create($other);

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $made['backup'], '--key-file' => $other, '--keep-key' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('does not open this backup', $output);
        $this->assertNothingWasDone();
    }

    public function test_a_key_that_cannot_be_kept_after_the_restore_is_told_plainly_and_does_not_undo_the_restore(): void
    {
        $made = $this->aBackupAndANewInstall();

        // Something that is not a file is in the way of backup.key: it is found when the key is written.
        mkdir($this->keptKeyPath(), 0700, true);

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $made['backup'], '--key-file' => $made['key'], '--keep-key' => true]);

        $this->assertSame(1, $exit, 'the exit code says the key was not kept');
        $this->assertStringContainsString('Restored 17 rows into '.$this->exportedTableCount().' tables.', $output);
        $this->assertStringContainsString('The restore finished, but the key file was not kept', $output);
        $this->assertStringContainsString('anvil:backup:key', $output);
        $this->assertSame($made['rows'], $this->snapshot(), 'the books are restored');
        $this->assertTrue(app(InstallState::class)->isInstalled());
    }

    public function test_the_key_is_not_printed_or_logged(): void
    {
        $log = $this->scratch().DIRECTORY_SEPARATOR.'application.log';
        config([
            'logging.default' => 'keep-key-test',
            'logging.channels.keep-key-test' => ['driver' => 'single', 'path' => $log, 'level' => 'debug'],
        ]);

        $made = $this->aBackupAndANewInstall();
        $key = BackupKeyFile::read($made['key']);

        [$exit, $output] = $this->artisanRun('anvil:backup:restore', ['file' => $made['backup'], '--key-file' => $made['key'], '--keep-key' => true]);
        $this->assertSame(0, $exit, $output);

        $text = $output.(is_file($log) ? (string) file_get_contents($log) : '');
        $this->assertStringContainsString('backup.key.kept', $text, 'the log notes that the key was kept');

        foreach ([$key, base64_encode($key), bin2hex($key), rtrim(strtr(base64_encode($key), '+/', '-_'), '=')] as $needle) {
            $this->assertStringNotContainsString($needle, $text, 'the key is in the output or the log');
        }

        $this->assertStringNotContainsString('anvil-backup-key:1:', $text);

        // The record of the key holds no key.
        $state = (string) file_get_contents($this->dataDirectory().DIRECTORY_SEPARATOR.'backup-key.json');
        $this->assertStringNotContainsString(base64_encode($key), $state);
        $this->assertStringNotContainsString(bin2hex($key), $state);
    }

    public function test_the_command_describes_the_option(): void
    {
        [$exit, $output] = $this->artisanRun('help', ['command_name' => 'anvil:backup:restore']);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('--keep-key', $output);
        $this->assertStringContainsString('Keep the key file given with --key-file', $output);
    }
}
