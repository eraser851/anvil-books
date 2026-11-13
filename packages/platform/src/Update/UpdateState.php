<?php

namespace Anvil\Platform\Update;

use Anvil\Core\Clock;
use Anvil\Platform\AtomicFile;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\StorageException;
use Carbon\CarbonImmutable;
use JsonException;

/**
 * The record of the latest update, update/update.json in the data folder: what
 * was prepared, where, the backup made before it, and how it ended. The Updates
 * page shows it, the update helper in the launchers reads the folders from it,
 * and the commands the helper runs write its steps.
 *
 * The steps ("state"):
 *
 *   prepared        the package was checked and unpacked beside the program
 *                   folder; nothing else has changed
 *   backed-up       the helper stopped the app and the backup before the update
 *                   was made; the program folders are being swapped
 *   installed       the new version is in place and answered
 *   rolled-back     the new version did not work: the old one was put back and
 *                   the books restored from the backup before the update
 *   rollback-failed the new version did not work and putting the old one back
 *                   did not work either; the message says what to do by hand
 *   not-installed   the update stopped before the program folders were touched
 *                   (the app could not be stopped, the backup failed, the folder
 *                   was in use); nothing changed
 *   discarded       a prepared update was thrown away
 *
 * It is a file in the data folder and not a table, like the backup run log: a
 * restore must not bring back another install's update history, and the record
 * must survive the very database the update may have to put back. Reading never
 * fails: a missing or damaged file reads as no update.
 */
final class UpdateState
{
    public const PREPARED = 'prepared';

    public const BACKED_UP = 'backed-up';

    public const INSTALLED = 'installed';

    public const ROLLED_BACK = 'rolled-back';

    public const ROLLBACK_FAILED = 'rollback-failed';

    public const NOT_INSTALLED = 'not-installed';

    public const DISCARDED = 'discarded';

    public const STATES = [self::PREPARED, self::BACKED_UP, self::INSTALLED, self::ROLLED_BACK, self::ROLLBACK_FAILED, self::NOT_INSTALLED, self::DISCARDED];

    /** The ends an update helper reports. */
    public const OUTCOMES = [self::INSTALLED, self::ROLLED_BACK, self::ROLLBACK_FAILED, self::NOT_INSTALLED];

    private const FIELDS = ['state', 'from', 'to', 'install_dir', 'staging_dir', 'previous_dir', 'package', 'key_id', 'prepared_at', 'backup_file', 'backup_path', 'backed_up_at', 'finished_at', 'reason', 'message'];

    public function folder(): string
    {
        return DataDirectory::path(UpdateFormat::STATE_FOLDER);
    }

    public function path(): string
    {
        return $this->folder().DIRECTORY_SEPARATOR.UpdateFormat::STATE_FILE;
    }

    /** Where the update helper says it is at work (see the launchers). */
    public function applyingPath(): string
    {
        return $this->folder().DIRECTORY_SEPARATOR.UpdateFormat::APPLYING_FILE;
    }

    /** Whether the update helper is at work: its marker is there and less than half an hour old. */
    public function isApplying(): bool
    {
        $path = $this->applyingPath();

        clearstatcache(true, $path);

        return is_file($path) && (int) @filemtime($path) > time() - 1800;
    }

    /**
     * The record, every field checked, or null when there is none or it is damaged.
     *
     * @return array<string, string|null>|null
     */
    public function read(): ?array
    {
        $path = $this->path();

        clearstatcache(true, $path);

        if (! is_file($path) || filesize($path) > 65536) {
            return null;
        }

        try {
            $data = json_decode((string) @file_get_contents($path), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($data) || ! in_array($data['state'] ?? null, self::STATES, true)) {
            return null;
        }

        $record = [];

        foreach (self::FIELDS as $field) {
            $value = $data[$field] ?? null;
            $record[$field] = is_string($value) && $value !== '' ? mb_substr($value, 0, 1000) : null;
        }

        foreach (['prepared_at', 'backed_up_at', 'finished_at'] as $field) {
            if ($record[$field] !== null && ! self::isTime($record[$field])) {
                $record[$field] = null;
            }
        }

        return $record;
    }

    /**
     * Replace the record.
     *
     * @param  array<string, string|null>  $record
     *
     * @throws UpdateException
     */
    public function write(array $record): void
    {
        $clean = [];

        foreach (self::FIELDS as $field) {
            $clean[$field] = $record[$field] ?? null;
        }

        try {
            AtomicFile::write($this->path(), json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
        } catch (StorageException|JsonException) {
            throw new UpdateException('The update could not be recorded in the data folder. Check that this app may write to it.');
        }
    }

    /**
     * Change some fields of the record (there must be one).
     *
     * @param  array<string, string|null>  $changes
     *
     * @throws UpdateException
     */
    public function update(array $changes): array
    {
        $record = $this->read() ?? throw new UpdateException('There is no update in progress.');
        $record = array_merge($record, array_intersect_key($changes, array_flip(self::FIELDS)));

        $this->write($record);

        return $record;
    }

    public static function now(): string
    {
        return Clock::utc()->format('Y-m-d\TH:i:s\Z');
    }

    private static function isTime(string $at): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $at) !== 1) {
            return false;
        }

        $time = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $at, 'UTC');

        return $time !== false && $time->format('Y-m-d\TH:i:s\Z') === $at;
    }
}
