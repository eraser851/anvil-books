<?php

namespace Anvil\Platform\Support;

use Anvil\Platform\AtomicFile;
use Anvil\Platform\StorageException;

/**
 * A small file that works once, in the data folder, which only the person who runs the
 * app can read. The desktop app hands its own window something secret this way, and never
 * in an address, on a command line or in a log. Setup's file is read here, and deleted as
 * it is read (Anvil\Platform\Install\SetupOpenFile); the page for a forgotten password is
 * read by the browser only, and deleted once it was used (Anvil\Platform\Password\ResetPass).
 */
final class OneTimeFile
{
    /** The file holds one short line. A larger one is not ours. */
    private const MAX_BYTES = 256;

    /**
     * What the file holds, or null when there is no usable file: none there, a link,
     * empty, too big, or (when $seconds is given) written longer ago than that. Except
     * for a link, which is not followed and not touched, the file is deleted either way.
     * A file that cannot be deleted is not used: it would work twice.
     */
    public static function take(string $path, ?int $seconds = null): ?string
    {
        clearstatcache(true, $path);

        if (is_link($path) || ! is_file($path)) {
            return null;
        }

        $age = time() - (int) @filemtime($path);
        $size = (int) @filesize($path);
        $text = $size >= 1 && $size <= self::MAX_BYTES ? @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1) : false;

        // Of two requests that read the file at the same moment, only the one that deletes it may use it.
        if (! @unlink($path) || $text === false) {
            return null;
        }

        // A little slack for a clock that was set back while the app was starting.
        if ($seconds !== null && ($age > $seconds || $age < -5)) {
            return null;
        }

        return $text;
    }

    /**
     * Put a new file there, readable by its owner only, in place of any that is there.
     * On Windows a file's mode means nothing, so the launcher makes an empty file first,
     * which only the person who runs the app may open; the text is then written into
     * that file, so it is never in one that others could read.
     *
     * @throws StorageException
     */
    public static function put(string $path, #[\SensitiveParameter] string $text): void
    {
        clearstatcache(true, $path);

        if (PHP_OS_FAMILY === 'Windows' && is_file($path) && ! is_link($path) && filesize($path) === 0) {
            if (@file_put_contents($path, $text, LOCK_EX) !== strlen($text)) {
                self::remove($path);

                throw new StorageException('A file could not be written to the data folder. Check that there is free space and that this site may write to it.');
            }

            return;
        }

        AtomicFile::write($path, $text);
    }

    public static function remove(string $path): void
    {
        clearstatcache(true, $path);

        if (is_file($path) || is_link($path)) {
            @unlink($path);
        }
    }
}
