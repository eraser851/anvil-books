<?php

namespace Tests\Support;

use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\BackupResult;
use Anvil\Platform\Backup\BackupSealer;
use Anvil\Platform\Backup\BackupSecret;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\KdfParams;
use Anvil\Platform\Backup\KeySource;
use Carbon\CarbonImmutable;

/**
 * Helpers for the backup tests. They go with Tests\Support\MovesAnInstall (the
 * install with data in it, and the wipe) and Tests\Concerns\RunsOnEngines.
 *
 * Backups are sealed with a key file by default (the app's default) or with a
 * passphrase. The passphrase is made cheap to turn into a key here, because the
 * tests make many backups; its real strength is not what these tests are about.
 */
trait MakesBackups
{
    protected const BACKUP_PASSPHRASE = 'correct horse battery staple 41';

    protected function setUpMakesBackups(): void
    {
        config([
            'anvil.backup.kdf' => 'low-memory',
            'anvil.backup.passphrase' => null,
            'anvil.backup.passphrase_file' => null,
            'anvil.backup.key_file' => null,
            'anvil.backup.directory' => null,
        ]);
    }

    protected function backupsFolder(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'backups';
    }

    /** Where the files that are not sealed go while a backup is made, checked or restored. */
    protected function scratchFolder(): string
    {
        return $this->dataDirectory().DIRECTORY_SEPARATOR.'tmp';
    }

    /**
     * The hidden work files of a backup, check or restore that are lying around, in the
     * scratch folder and in the backups folder. Nothing should be, once a step has ended.
     *
     * @return list<string>
     */
    protected function workFilesLeft(): array
    {
        return array_merge(
            glob($this->scratchFolder().DIRECTORY_SEPARATOR.'.anvil-*') ?: [],
            glob($this->backupsFolder().DIRECTORY_SEPARATOR.'.anvil-backup-*') ?: [],
            glob($this->backupsFolder().DIRECTORY_SEPARATOR.'.anvil-export-*') ?: [],
        );
    }

    /** Make the key file the app would make, and return its path. */
    protected function useKeyFile(): string
    {
        $path = app(KeySource::class)->defaultKeyFilePath();

        $this->assertTrue(BackupKeyFile::create($path));

        return $path;
    }

    protected function usePassphrase(): void
    {
        config(['anvil.backup.passphrase' => self::BACKUP_PASSPHRASE]);
    }

    protected function makeBackup(string $trigger = 'command'): BackupResult
    {
        return app(BackupService::class)->backup($trigger);
    }

    /**
     * Seal an export archive into a backup file in the scratch folder, the way
     * the app does, with the choice of product, version and secret that a test
     * needs to make a backup the app would never make itself.
     */
    protected function sealArchive(string $archive, BackupSecret $secret, string $product = 'books', ?string $version = null, string $name = 'sealed.anvilbak'): string
    {
        $destination = $this->scratch().DIRECTORY_SEPARATOR.bin2hex(random_bytes(3)).'-'.$name;

        (new BackupSealer)->seal($archive, $destination, $secret, KdfParams::profile('low-memory'), $product, $version, CarbonImmutable::now('UTC'));

        return $destination;
    }

    /** A secret read from a key file. */
    protected function secretFromKeyFile(string $path): BackupSecret
    {
        return KeySource::fromKeyFile($path);
    }

    /**
     * The backups in the folder, by name, oldest first.
     *
     * @return list<string>
     */
    protected function backupNames(): array
    {
        $names = array_values(array_filter(
            scandir($this->backupsFolder()) ?: [],
            static fn (string $name): bool => str_ends_with($name, '.anvilbak')
        ));

        sort($names);

        return $names;
    }

    /** A copy of a file in the scratch folder, which survives wipeInstall(). */
    protected function copyOut(string $path, ?string $name = null): string
    {
        $target = $this->scratch().DIRECTORY_SEPARATOR.($name ?? basename($path));

        copy($path, $target);

        return $target;
    }

    /** A copy of a file with some bytes changed: $change gets the bytes and returns the new bytes. */
    protected function changedCopy(string $path, callable $change, string $name = 'changed.anvilbak'): string
    {
        $target = $this->scratch().DIRECTORY_SEPARATOR.bin2hex(random_bytes(3)).'-'.$name;

        file_put_contents($target, $change((string) file_get_contents($path)));

        return $target;
    }

    /** The byte at $offset with its bits flipped. */
    protected static function flipped(string $bytes, int $offset): string
    {
        $bytes[$offset] = chr(ord($bytes[$offset]) ^ 0x01);

        return $bytes;
    }

    /** Every file under a folder, as path => contents, for "did anything change". */
    protected function allFilesUnder(string $folder): array
    {
        $files = [];

        foreach (is_dir($folder) ? (scandir($folder) ?: []) : [] as $name) {
            if ($name !== '.' && $name !== '..' && is_file($folder.DIRECTORY_SEPARATOR.$name)) {
                $files[$name] = sha1_file($folder.DIRECTORY_SEPARATOR.$name);
            }
        }

        ksort($files);

        return $files;
    }
}
