<?php

namespace Anvil\Platform\Backup;

use Anvil\Platform\DataDirectory;
use Anvil\Platform\Transfer\Exporter;
use Anvil\Platform\Transfer\ExportFormat;
use Anvil\Platform\Transfer\TransferException;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\File\Exception\FileException;

/**
 * The folder where backups are kept: backups/ in the data folder, or the folder
 * named by ANVIL_BACKUP_DIR. It is made private to its owner (mode 0700 where
 * the platform has modes), is never inside public/, and only files whose names
 * are exactly those of this product's backups are ever listed, downloaded or
 * deleted. Anything else in the folder is left alone.
 */
final class BackupStore
{
    public function path(): string
    {
        $configured = config('anvil.backup.directory');

        if (is_string($configured) && trim($configured) !== '') {
            return rtrim($configured, '/\\');
        }

        return DataDirectory::path(BackupFormat::FOLDER);
    }

    /**
     * Make sure the folder exists and can be written to, and is not inside public/.
     *
     * @throws BackupException
     */
    public function prepare(): string
    {
        $folder = $this->path();

        if (! self::isFullPath($folder)) {
            throw new BackupException('ANVIL_BACKUP_DIR must be a full path, such as /var/backups/anvil or D:\Backups\Anvil, because the scheduler and the web server do not run in the same folder.');
        }

        try {
            Exporter::refuseInsidePublic($folder.DIRECTORY_SEPARATOR.'x');
        } catch (TransferException) {
            throw new BackupException('The backups folder is inside the public folder, where the web server could hand its files out, so nothing was written there. Choose a folder outside it with ANVIL_BACKUP_DIR.');
        }

        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new BackupException('The backups folder could not be created. Check that this site may write there.');
        }

        if (! is_writable($folder)) {
            throw new BackupException('The backups folder cannot be written to.');
        }

        return $folder;
    }

    /**
     * Every backup in the folder, newest first. A missing folder holds none.
     *
     * @return list<BackupFile>
     */
    public function list(): array
    {
        $folder = $this->path();
        $files = [];

        if (! self::isFullPath($folder)) {
            return [];
        }

        // Not glob(): a folder name with brackets in it would be read as a pattern.
        foreach (is_dir($folder) ? (@scandir($folder) ?: []) : [] as $name) {
            $parsed = BackupFormat::parseName($name);
            $path = $folder.DIRECTORY_SEPARATOR.$name;

            if ($parsed === null || ! is_file($path) || is_link($path)) {
                continue;
            }

            $files[] = new BackupFile($name, $path, (int) filesize($path), $parsed['time'], $parsed['serial']);
        }

        usort($files, static fn (BackupFile $a, BackupFile $b): int => [$b->time->getTimestamp(), $b->serial] <=> [$a->time->getTimestamp(), $a->serial]);

        return $files;
    }

    /** The backup with exactly this name, or null. */
    public function find(string $name): ?BackupFile
    {
        foreach ($this->list() as $file) {
            if ($file->name === $name) {
                return $file;
            }
        }

        return null;
    }

    /** The name for a new backup made at this time: the first that is free. */
    public function nextName(CarbonInterface $at): string
    {
        $serial = 1;

        do {
            $name = BackupFormat::fileName($at, $serial);
            $serial++;
        } while (file_exists($this->path().DIRECTORY_SEPARATOR.$name));

        return $name;
    }

    /**
     * The name of a temporary file for a backup that is being sealed: in the
     * backups folder, so it can be renamed into place, hidden and recognisable
     * so a leftover can be swept up. It holds only sealed bytes.
     */
    public function temporaryName(string $kind): string
    {
        return $this->path().DIRECTORY_SEPARATOR.BackupFormat::TEMPORARY_PREFIX.bin2hex(random_bytes(8)).'.'.$kind;
    }

    /**
     * Where the files that are NOT sealed go while a backup is made, checked or
     * restored: tmp/ in the data folder. The export's archive and its table
     * files, and the decrypted archive of a check or a restore, are the whole
     * install in the clear. They never go in the backups folder, because that is
     * the folder people copy, sync and upload.
     */
    public function scratchPath(): string
    {
        return DataDirectory::path(BackupFormat::SCRATCH_FOLDER);
    }

    /**
     * Make sure the scratch folder exists, is private (mode 0700 where the
     * platform has modes), can be written to and is not inside public/.
     *
     * @throws BackupException
     */
    public function prepareScratch(): string
    {
        $folder = $this->scratchPath();

        try {
            Exporter::refuseInsidePublic($folder.DIRECTORY_SEPARATOR.'x');
        } catch (TransferException) {
            throw new BackupException('The data folder is inside the public folder, where the web server could hand its files out, so nothing was written there. Move it outside with ANVIL_DATA_DIR.');
        }

        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new BackupException('The folder for temporary files could not be created. Check that this site may write to the data folder.');
        }

        if (! is_writable($folder)) {
            throw new BackupException('The folder for temporary files cannot be written to.');
        }

        return $folder;
    }

    /** The name of a file in the scratch folder: hidden, and recognisable so a leftover can be swept up. */
    public function scratchName(string $kind): string
    {
        return $this->scratchPath().DIRECTORY_SEPARATOR.BackupFormat::TEMPORARY_PREFIX.bin2hex(random_bytes(8)).'.'.$kind;
    }

    /**
     * Move a backup that was uploaded in a browser out of the system's temporary
     * folder and into the private scratch folder, under a hidden name, at once.
     * It holds only sealed bytes, but it is still the whole install, so it is
     * kept in the one folder that is private to its owner (mode 0700 and 0600
     * where the platform has modes), never in the backups folder, and is deleted
     * at shutdown even after a fatal error. The caller deletes it when it is
     * done; the next backup, check or restore deletes one that is an hour old.
     *
     * @throws BackupException
     */
    public function stageUpload(UploadedFile $upload): string
    {
        if (! $upload->isValid()) {
            throw new BackupException('The backup file did not arrive whole. Try uploading it again.');
        }

        $this->prepareScratch();
        $this->sweepStale();

        $path = $this->scratchName('upload');
        $this->deleteAtShutdown($path);

        try {
            $upload->move(dirname($path), basename($path));
        } catch (FileException) {
            throw new BackupException('The uploaded backup could not be stored. Check that this site may write to the data folder and that it has free space.');
        }

        @chmod($path, 0600);

        return $path;
    }

    /**
     * Have a file deleted when this PHP process ends, even when it ends by a
     * fatal error, the time limit or running out of memory, which skip the
     * "finally" blocks. Harmless when the file is already gone.
     */
    public function deleteAtShutdown(string $path): void
    {
        register_shutdown_function(static function () use ($path): void {
            if (is_file($path)) {
                @unlink($path);
            }
        });
    }

    /**
     * Delete leftovers of a backup that died half-way, from the scratch folder
     * and from the backups folder: files of ours, or of an export in progress,
     * that are more than an hour old. Those in the scratch folder can hold the
     * data of the whole install in the clear, so they are not left lying around.
     */
    public function sweepStale(): void
    {
        foreach ([$this->scratchPath(), $this->path()] as $folder) {
            if (! self::isFullPath($folder)) {
                continue;
            }

            foreach (is_dir($folder) ? (@scandir($folder) ?: []) : [] as $name) {
                $path = $folder.DIRECTORY_SEPARATOR.$name;
                $ours = str_starts_with($name, BackupFormat::TEMPORARY_PREFIX) || str_starts_with($name, ExportFormat::TEMPORARY_PREFIX);

                if ($ours && is_file($path) && (int) @filemtime($path) < time() - BackupFormat::STALE_AFTER) {
                    @unlink($path);
                }
            }
        }
    }

    /** Whether a path starts at the top of a drive or a share (/..., C:\... or \\server\...), and not in the folder the program happens to run in. */
    private static function isFullPath(string $path): bool
    {
        return preg_match('~^(/|[A-Za-z]:[\\\\/]|\\\\\\\\)~', $path) === 1;
    }

    /** The lock file that is held while a backup is made. */
    public function lockPath(): string
    {
        return $this->path().DIRECTORY_SEPARATOR.BackupFormat::LOCK_FILE;
    }
}
