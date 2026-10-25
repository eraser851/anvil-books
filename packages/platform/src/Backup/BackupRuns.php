<?php

namespace Anvil\Platform\Backup;

use Anvil\Platform\AtomicFile;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\StorageException;
use Carbon\CarbonImmutable;
use JsonException;

/**
 * The record of backup runs: when, how it was started, the file and its size,
 * whether it was verified, and, when it failed, the reason. It is a small JSON
 * file in the data folder (backup-runs.json), newest run first, that keeps the
 * last 60 runs.
 *
 * It is a file and not a database table on purpose: a table would be exported
 * and restored with the books, so a restore would bring back the history of
 * the install the backup came from, and the record would be lost together with
 * a database that is the very thing being recovered.
 *
 * What goes in is a time, a file name, a number and a plain sentence from this
 * application. Never a passphrase, a key, or the text of a database or system
 * error. Reading never fails: a missing or damaged file reads as no runs.
 */
final class BackupRuns
{
    public const STATUS_VERIFIED = 'verified';

    /** Made, but the check after making it was switched off. */
    public const STATUS_MADE = 'made';

    public const STATUS_FAILED = 'failed';

    /** How a run was started: the daily schedule, "Back up now", a command, the catch-up check after a missed day, or an update (the backup just before it). */
    public const TRIGGERS = ['scheduled', 'manual', 'command', 'catch-up', 'update'];

    private const MAX_BYTES = 262144;

    public function path(): string
    {
        return DataDirectory::path(BackupFormat::RUNS_FILE);
    }

    /**
     * Add a run at the front. A record that cannot be written is not an error
     * for the backup: the file is the thing that matters.
     *
     * @param  array{at: string, trigger: string, status: string, file: string|null, bytes: int|null, error: string|null}  $run
     */
    public function record(array $run): void
    {
        $runs = array_slice([$run, ...$this->all()], 0, BackupFormat::MAX_RUNS);

        try {
            AtomicFile::write($this->path(), json_encode($runs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
        } catch (StorageException|JsonException) {
            // Nothing to do: the run itself has already succeeded or failed.
        }
    }

    /**
     * The runs, newest first.
     *
     * @return list<array{at: string, trigger: string, status: string, file: string|null, bytes: int|null, error: string|null}>
     */
    public function all(): array
    {
        $path = $this->path();

        clearstatcache(true, $path);

        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            return [];
        }

        $json = @file_get_contents($path);

        if ($json === false) {
            return [];
        }

        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (! is_array($data) || ! array_is_list($data)) {
            return [];
        }

        $runs = [];

        foreach ($data as $run) {
            $clean = self::clean($run);

            if ($clean !== null) {
                $runs[] = $clean;
            }
        }

        return $runs;
    }

    /**
     * @return array{at: string, trigger: string, status: string, file: string|null, bytes: int|null, error: string|null}|null
     */
    public function last(): ?array
    {
        return $this->all()[0] ?? null;
    }

    /**
     * The newest run that made a backup.
     *
     * @return array{at: string, trigger: string, status: string, file: string|null, bytes: int|null, error: string|null}|null
     */
    public function lastSuccess(): ?array
    {
        foreach ($this->all() as $run) {
            if ($run['status'] !== self::STATUS_FAILED) {
                return $run;
            }
        }

        return null;
    }

    /**
     * The file of the newest backup made just before an update, while the run log
     * still remembers it. Retention keeps it: it is the one way back to the version
     * before the update, since a backup can only be restored by the version that
     * made it.
     */
    public function lastBeforeUpdate(): ?string
    {
        foreach ($this->all() as $run) {
            if ($run['trigger'] === 'update' && $run['status'] !== self::STATUS_FAILED && $run['file'] !== null) {
                return $run['file'];
            }
        }

        return null;
    }

    /** Whether this is a real UTC time written like 2026-10-22T02:30:00Z (not 2026-13-45T25:61:61Z). */
    private static function isTime(string $at): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $at) !== 1) {
            return false;
        }

        $time = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $at, 'UTC');

        return $time !== false && $time->format('Y-m-d\TH:i:s\Z') === $at;
    }

    /**
     * A run as it is read: every field checked, anything else dropped.
     *
     * @return array{at: string, trigger: string, status: string, file: string|null, bytes: int|null, error: string|null}|null
     */
    private static function clean(mixed $run): ?array
    {
        if (! is_array($run)) {
            return null;
        }

        $at = $run['at'] ?? null;
        $status = $run['status'] ?? null;
        $trigger = $run['trigger'] ?? null;

        if (! is_string($at) || ! self::isTime($at)
            || ! in_array($status, [self::STATUS_VERIFIED, self::STATUS_MADE, self::STATUS_FAILED], true)
            || ! in_array($trigger, self::TRIGGERS, true)) {
            return null;
        }

        $file = $run['file'] ?? null;
        $bytes = $run['bytes'] ?? null;
        $error = $run['error'] ?? null;

        return [
            'at' => $at,
            'trigger' => $trigger,
            'status' => $status,
            'file' => is_string($file) && BackupFormat::parseName($file) !== null ? $file : null,
            'bytes' => is_int($bytes) && $bytes >= 0 ? $bytes : null,
            'error' => is_string($error) ? mb_substr($error, 0, 500) : null,
        ];
    }
}
