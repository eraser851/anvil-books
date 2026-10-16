<?php

namespace Anvil\Platform;

/**
 * Writes a whole file in one step, so a reader (or a crash) never sees half
 * of it: the contents go into a new file beside the target, and that file then
 * replaces the target.
 */
final class AtomicFile
{
    /**
     * Replace the file at $path with $contents.
     *
     * The folder is created if it is missing, with permissions for the owner
     * only. The new file is private to the owner too (mode 0600) where the
     * platform supports file permissions; on Windows the mode has no effect.
     *
     * @throws StorageException
     */
    public static function write(string $path, string $contents, int $mode = 0600): void
    {
        $folder = dirname($path);

        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new StorageException('The data folder could not be created.');
        }

        $temporary = $folder.DIRECTORY_SEPARATOR.'.'.basename($path).'.'.bin2hex(random_bytes(6)).'.tmp';

        // Owner-only from the first byte, so the contents are never readable
        // by others even for a moment.
        $previous = umask(0077);

        try {
            $handle = @fopen($temporary, 'xb');
        } finally {
            umask($previous);
        }

        if ($handle === false) {
            throw new StorageException('A file could not be written to the data folder. Check that the folder exists and that this site may write to it.');
        }

        $written = @fwrite($handle, $contents);
        $flushed = $written === strlen($contents) && @fflush($handle) && @fsync($handle);
        @fclose($handle);

        if (! $flushed) {
            @unlink($temporary);

            throw new StorageException('A file could not be written to the data folder. Check that there is free space and that this site may write to it.');
        }

        @chmod($temporary, $mode);

        if (! @rename($temporary, $path)) {
            @unlink($temporary);

            throw new StorageException('A file in the data folder could not be replaced. Check that this site may write to it.');
        }
    }
}
