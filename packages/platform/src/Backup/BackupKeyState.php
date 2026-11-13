<?php

namespace Anvil\Platform\Backup;

use Anvil\Core\Clock;
use Anvil\Platform\AtomicFile;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\StorageException;
use Carbon\CarbonImmutable;
use JsonException;

/**
 * What this install knows about copies of its backup key file: when the key
 * file was made, when it was kept from a restore (see KeyKeeper) instead of
 * made here, whether the owner has said that a copy is saved somewhere else,
 * and how many times a copy was downloaded and when last. It is a small JSON
 * file in the data folder (backup-key.json).
 *
 * It never holds the key, or anything made from it. Like the run log it is a
 * file and not a database table, on purpose: a table would be exported and
 * restored with the books, and a restored install would claim a copy of a key
 * file that it does not have.
 *
 * Reading never fails: a missing or damaged file reads as "nothing known", which
 * means the owner has not confirmed a copy.
 */
final class BackupKeyState
{
    /** The file is tiny. A larger one is not ours. */
    private const MAX_BYTES = 4096;

    public function path(): string
    {
        return DataDirectory::path(BackupFormat::KEY_STATE_FILE);
    }

    /**
     * @return array{made_at: string|null, kept_at: string|null, saved_at: string|null, downloads: int, last_download_at: string|null}
     */
    public function read(): array
    {
        $state = ['made_at' => null, 'kept_at' => null, 'saved_at' => null, 'downloads' => 0, 'last_download_at' => null];
        $path = $this->path();

        clearstatcache(true, $path);

        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            return $state;
        }

        $json = @file_get_contents($path);

        if ($json === false) {
            return $state;
        }

        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $state;
        }

        if (! is_array($data)) {
            return $state;
        }

        foreach (['made_at', 'kept_at', 'saved_at', 'last_download_at'] as $field) {
            $value = $data[$field] ?? null;
            $state[$field] = is_string($value) && self::isTime($value) ? $value : null;
        }

        $downloads = $data['downloads'] ?? 0;
        $state['downloads'] = is_int($downloads) && $downloads >= 0 ? min($downloads, 1000000) : 0;

        return $state;
    }

    /** The key file was just made: no copy is saved yet and none was downloaded. */
    public function noteMade(): bool
    {
        return $this->write(['made_at' => self::now(), 'kept_at' => null, 'saved_at' => null, 'downloads' => 0, 'last_download_at' => null]);
    }

    /**
     * The key file was just put in place from the key file of a restore (see KeyKeeper). It counts as
     * a new key file here, so it starts with no confirmed copy, and it is marked as kept, not made.
     */
    public function noteKept(): bool
    {
        $now = self::now();

        return $this->write(['made_at' => $now, 'kept_at' => $now, 'saved_at' => null, 'downloads' => 0, 'last_download_at' => null]);
    }

    /** A copy of the key file was sent to the owner's browser. */
    public function noteDownloaded(): bool
    {
        $state = $this->read();
        $state['downloads']++;
        $state['last_download_at'] = self::now();

        return $this->write($state);
    }

    /** The owner says a copy is saved somewhere other than this computer. */
    public function confirmSaved(): bool
    {
        $state = $this->read();
        $state['saved_at'] = self::now();

        return $this->write($state);
    }

    /**
     * @param  array{made_at: string|null, kept_at: string|null, saved_at: string|null, downloads: int, last_download_at: string|null}  $state
     */
    private function write(array $state): bool
    {
        // A key file that was made here has no "kept_at"; the file only mentions it for a kept one.
        if ($state['kept_at'] === null) {
            unset($state['kept_at']);
        }

        try {
            AtomicFile::write($this->path(), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
        } catch (StorageException|JsonException) {
            return false;
        }

        return true;
    }

    private static function now(): string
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
