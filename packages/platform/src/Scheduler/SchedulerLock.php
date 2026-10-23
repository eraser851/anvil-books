<?php

namespace Anvil\Platform\Scheduler;

/**
 * The lock that makes sure only one scheduler runs for a data folder.
 *
 * It is a file lock on a file in the data folder, taken without waiting. The
 * system lets go of it when the process ends, however it ends (a crash, the
 * task manager, a power cut), so a scheduler that died never blocks the next
 * one, which a "process number file" alone cannot promise: that file can
 * outlive the process, and the number can be given to another program.
 */
final class SchedulerLock
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(private readonly string $path) {}

    /** Take the lock. False when another process holds it (or the file cannot be used). */
    public function acquire(): bool
    {
        if ($this->handle !== null) {
            return true;
        }

        $folder = dirname($this->path);

        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            return false;
        }

        $handle = @fopen($this->path, 'c');

        if ($handle === false) {
            return false;
        }

        if (! @flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        @chmod($this->path, 0600);
        $this->handle = $handle;

        return true;
    }

    public function held(): bool
    {
        return $this->handle !== null;
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }

        @flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }
}
