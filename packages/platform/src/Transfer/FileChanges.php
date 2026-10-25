<?php

namespace Anvil\Platform\Transfer;

use Anvil\Platform\AtomicFile;
use Anvil\Platform\StorageException;

/**
 * Remembers what the files an import is about to replace held, so that a
 * failure can put every one of them back, or remove the ones that did not
 * exist before. An import changes the database and the data folder together;
 * the database is undone by its transaction, and the files by this.
 *
 * Call remember() (or write(), which calls it) before a file is changed. Only
 * the first call for a path counts: that is the state to go back to.
 */
final class FileChanges
{
    /** @var array<string, string|null> path => what the file held before, or null if it did not exist */
    private array $before = [];

    /** @var list<string> folders that did not exist before the first change */
    private array $newFolders = [];

    /**
     * Note the state of a file, before something else (InstallState, say)
     * changes it.
     *
     * @throws StorageException the file is there but cannot be read
     */
    public function remember(string $path): void
    {
        if (array_key_exists($path, $this->before)) {
            return;
        }

        clearstatcache(true, $path);

        if (is_file($path)) {
            $contents = @file_get_contents($path);

            if ($contents === false) {
                throw new StorageException('A file in the data folder could not be read, so it was left as it is.');
            }

            $this->before[$path] = $contents;

            return;
        }

        $this->before[$path] = null;

        $folder = dirname($path);

        if (! is_dir($folder) && ! in_array($folder, $this->newFolders, true)) {
            $this->newFolders[] = $folder;
        }
    }

    /**
     * Replace a file in one step (see AtomicFile), after noting what it held.
     *
     * @throws StorageException
     */
    public function write(string $path, string $contents): void
    {
        $this->remember($path);

        AtomicFile::write($path, $contents);
    }

    /**
     * Put every remembered file back as it was: replaced files get their old
     * contents again, new files are deleted, and folders that were made for
     * them are removed if nothing else is in them. Never throws: it is the
     * clean-up after a failure, and it does what it can.
     */
    public function rollBack(): void
    {
        foreach (array_reverse($this->before, true) as $path => $contents) {
            try {
                if ($contents === null) {
                    clearstatcache(true, $path);

                    if (is_file($path)) {
                        @unlink($path);
                    }
                } else {
                    AtomicFile::write($path, $contents);
                }
            } catch (StorageException) {
                // Nothing more can be done for this file. The others still can.
            }
        }

        foreach (array_reverse($this->newFolders) as $folder) {
            @rmdir($folder);
        }

        $this->before = [];
        $this->newFolders = [];
    }
}
