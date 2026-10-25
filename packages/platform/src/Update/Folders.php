<?php

namespace Anvil\Platform\Update;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Small folder helpers for the updater: removing a folder the updater made
 * itself (a half-unpacked package, a prepared update that is thrown away), and
 * free space.
 *
 * removeTree() never follows a link: a link inside the folder is removed as a
 * link, and whatever it points to is left alone. It refuses a path that is not
 * absolute, or that is the top of a drive.
 */
final class Folders
{
    /** Remove a folder and everything in it. Returns whether it is gone. */
    public static function removeTree(string $folder): bool
    {
        clearstatcache();

        if (! self::isSafeToRemove($folder)) {
            return false;
        }

        if (is_link($folder) || is_file($folder)) {
            return @unlink($folder) || (PHP_OS_FAMILY === 'Windows' && @rmdir($folder));
        }

        if (! is_dir($folder)) {
            return true;
        }

        // Collect first and let go of the iterator: on Windows an open folder cannot be removed.
        $paths = [];
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $paths[$item->getPathname()] = $item->isDir() && ! $item->isLink();
        }

        unset($items, $item);

        foreach ($paths as $path => $isFolder) {
            if ($isFolder) {
                @rmdir($path);
            } elseif (! @unlink($path) && PHP_OS_FAMILY === 'Windows') {
                // A link to a folder (a junction) on Windows is removed like a folder, which leaves what it points to.
                @rmdir($path);
            }
        }

        @rmdir($folder);
        clearstatcache();

        return ! file_exists($folder);
    }

    /** Whether a path is absolute and not the top of a drive or the file system. */
    public static function isSafeToRemove(string $path): bool
    {
        $path = rtrim($path, '/\\');

        if (preg_match('~^(/|[A-Za-z]:[\\\\/]|\\\\\\\\)~', $path.DIRECTORY_SEPARATOR) !== 1) {
            return false;
        }

        return $path !== '' && preg_match('~^([A-Za-z]:)?$~', $path) !== 1;
    }

    /** Free bytes on the disk that holds $path (or the nearest folder above it that exists), or null when unknown. */
    public static function freeBytes(string $path): ?int
    {
        while (! is_dir($path)) {
            $parent = dirname($path);

            if ($parent === $path) {
                return null;
            }

            $path = $parent;
        }

        $free = @disk_free_space($path);

        return $free === false ? null : (int) $free;
    }
}
