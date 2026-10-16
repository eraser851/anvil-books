<?php

namespace Anvil\Platform;

/**
 * The folder where this installation keeps its data, read from config/anvil.php.
 */
final class DataDirectory
{
    /**
     * The data folder, or a path inside it.
     *
     * The folder is not created here; this only works out where it is.
     */
    public static function path(string $relative = ''): string
    {
        $base = rtrim((string) config('anvil.data_dir'), '/\\');
        $relative = trim($relative, '/\\');

        return $relative === '' ? $base : $base.DIRECTORY_SEPARATOR.$relative;
    }

    /**
     * Whether files can be written to the data folder. If the folder does not
     * exist yet, this asks about the nearest folder above it that does, because
     * that is where it would be created. Nothing is created or changed.
     */
    public static function isWritable(): bool
    {
        $folder = self::path();

        if ($folder === '') {
            return false;
        }

        while (! is_dir($folder)) {
            $parent = dirname($folder);

            // A file in the way, or no folder at all up to the root: it can never be created.
            if (file_exists($folder) || $parent === $folder) {
                return false;
            }

            $folder = $parent;
        }

        return is_writable($folder);
    }
}
