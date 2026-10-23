<?php

namespace Anvil\Platform\Scheduler;

use Anvil\Platform\AtomicFile;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\StorageException;
use JsonException;

/**
 * The files the desktop scheduler keeps in the data folder, and nothing else:
 *
 *  - scheduler.lock   held (a file lock, which the system lets go of when the
 *                     process ends, however it ends) by the one scheduler that is
 *                     running, so two never run at once;
 *  - scheduler.json   who is running: its process number, when it started, when
 *                     it last ran the schedule and what that gave. Written by the
 *                     scheduler, removed when it ends cleanly, read by the
 *                     launcher to find the process. It holds no secret;
 *  - scheduler.stop   an empty file: whoever stops the app makes it to ask the
 *                     scheduler to stop (the Windows launcher does), and the
 *                     scheduler deletes it when it has seen it;
 *  - logs/scheduler.log   what the scheduler says (see SchedulerLog).
 *
 * The folder is the data folder unless one is given (the tests give one).
 */
final class SchedulerFiles
{
    public const LOCK = 'scheduler.lock';

    public const STATUS = 'scheduler.json';

    public const STOP = 'scheduler.stop';

    public const LOG = 'logs/scheduler.log';

    /** The status file is tiny. A larger one is not ours. */
    private const MAX_STATUS_BYTES = 4096;

    public function __construct(private readonly ?string $folder = null) {}

    /** A file in the folder, by one of the names above (a name with a slash is a path inside it). */
    public function path(string $name): string
    {
        $name = str_replace('/', DIRECTORY_SEPARATOR, $name);

        if ($this->folder === null) {
            return DataDirectory::path($name);
        }

        return rtrim($this->folder, '/\\').DIRECTORY_SEPARATOR.$name;
    }

    // The stop request ---------------------------------------------------------------------------------

    /** Ask the scheduler to stop. */
    public function requestStop(): void
    {
        @touch($this->path(self::STOP));
    }

    public function stopRequested(): bool
    {
        clearstatcache(true, $this->path(self::STOP));

        return is_file($this->path(self::STOP));
    }

    public function clearStop(): void
    {
        if (is_file($this->path(self::STOP))) {
            @unlink($this->path(self::STOP));
        }
    }

    // The status ---------------------------------------------------------------------------------------

    /**
     * @param  array{pid: int, port: int|null, started_at: string, last_run_at: string|null, last_exit: int|null}  $status
     */
    public function writeStatus(array $status): bool
    {
        try {
            AtomicFile::write($this->path(self::STATUS), json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
        } catch (StorageException|JsonException) {
            return false;
        }

        return true;
    }

    /**
     * Who is running, or null when the file is missing or is not a status file.
     *
     * @return array{pid: int, port: int|null, started_at: string, last_run_at: string|null, last_exit: int|null}|null
     */
    public function readStatus(): ?array
    {
        $path = $this->path(self::STATUS);

        clearstatcache(true, $path);

        if (! is_file($path) || filesize($path) > self::MAX_STATUS_BYTES) {
            return null;
        }

        $json = @file_get_contents($path);

        if ($json === false) {
            return null;
        }

        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($data) || ! is_int($data['pid'] ?? null) || ! is_string($data['started_at'] ?? null)) {
            return null;
        }

        $port = $data['port'] ?? null;
        $lastRun = $data['last_run_at'] ?? null;
        $lastExit = $data['last_exit'] ?? null;

        return [
            'pid' => $data['pid'],
            'port' => is_int($port) ? $port : null,
            'started_at' => $data['started_at'],
            'last_run_at' => is_string($lastRun) ? $lastRun : null,
            'last_exit' => is_int($lastExit) ? $lastExit : null,
        ];
    }

    public function forgetStatus(): void
    {
        if (is_file($this->path(self::STATUS))) {
            @unlink($this->path(self::STATUS));
        }
    }
}
