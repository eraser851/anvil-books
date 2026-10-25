<?php

namespace Anvil\Platform\Backup;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * What a backup file is, in one place: its name, version, byte layout and
 * limits. The layout is described for people in docs/backup-restore.md, and a
 * change to it changes VERSION.
 *
 *     offset       size   what
 *     0            8      the magic bytes "ANVILBKP"
 *     8            4      H, the length of the header, as a 32-bit big-endian number
 *     12           H      the header: a JSON object (see BackupHeader), padded with spaces
 *     12 + H       72     the wrapped data key: a 24-byte nonce, the 32-byte data key
 *                         sealed with XChaCha20-Poly1305 under the key made from the
 *                         passphrase or key file, and its 16-byte tag. The 12 + H bytes
 *                         before it are the sealed data's associated data, so a changed
 *                         header cannot be opened.
 *     12 + H + 72  ...    the payload: a libsodium secretstream (XChaCha20-Poly1305) of
 *                         the export archive, in blocks of 64 KiB, ending in a block
 *                         tagged FINAL.
 */
final class BackupFormat
{
    /** Written in every header as "format". */
    public const NAME = 'anvil-backup';

    /** The layout version. A reader reads this version and refuses every other. */
    public const VERSION = 1;

    public const MAGIC = 'ANVILBKP';

    /** Magic (8) and the header length (4). */
    public const PREFIX_BYTES = 12;

    /** The header is always this long in version 1: its JSON, padded with spaces. */
    public const HEADER_BYTES = 1024;

    /** The shortest and longest header a reader accepts. */
    public const MIN_HEADER_BYTES = 64;

    public const MAX_HEADER_BYTES = 65536;

    /** 24-byte nonce, 32-byte data key, 16-byte tag. */
    public const WRAP_BYTES = 72;

    /** Bytes of the export archive in each block of the payload. */
    public const CHUNK_BYTES = 65536;

    public const CIPHER = 'xchacha20poly1305-secretstream';

    public const KDF = 'argon2id13';

    public const SALT_BYTES = 16;

    /** The file name extension of a backup. */
    public const EXTENSION = 'anvilbak';

    /** The folder inside the data folder where backups are kept. */
    public const FOLDER = 'backups';

    /**
     * The folder inside the data folder where everything that is not sealed is
     * put while a backup is made, checked or restored. Never the backups folder.
     */
    public const SCRATCH_FOLDER = 'tmp';

    /** The key file in the data folder, when the environment names none. */
    public const KEY_FILE = 'backup.key';

    /** The run log in the data folder. */
    public const RUNS_FILE = 'backup-runs.json';

    /** What this install knows about copies of its key file (never the key), in the data folder. */
    public const KEY_STATE_FILE = 'backup-key.json';

    /** Held while a backup is made, so two never run at once. Kept in the backups folder. */
    public const LOCK_FILE = '.anvil-backup.lock';

    /** Temporary files of a backup, a verify or a restore start with this. */
    public const TEMPORARY_PREFIX = '.anvil-backup-';

    /** Context bound into the sealed data, so a backup's data cannot be read as anything else. */
    public const PAYLOAD_CONTEXT = 'anvil-backup/1/payload';

    public const WRAP_CONTEXT = 'anvil-backup/1/key-wrap';

    public const KEY_ID_CONTEXT = 'anvil-backup/1/key-id';

    /** The 8-byte context for deriving the wrapping key from a key file's key. */
    public const KEY_FILE_CONTEXT = 'ANVLBKUP';

    /** A leftover temporary file older than this (seconds) is deleted by the next backup. */
    public const STALE_AFTER = 3600;

    /** The run log keeps this many runs. */
    public const MAX_RUNS = 60;

    /** The shortest passphrase accepted, in characters. */
    public const MIN_PASSPHRASE_CHARS = 12;

    /** The longest passphrase accepted, in bytes. */
    public const MAX_PASSPHRASE_BYTES = 1024;

    /** A backup's name, like anvil-books-backup-20261022-023000.anvilbak (UTC). A second backup in the same second gets -2, -3 ... */
    public static function fileName(CarbonInterface $at, int $serial = 1): string
    {
        $name = 'anvil-'.config('anvil.product').'-backup-'.CarbonImmutable::instance($at)->setTimezone('UTC')->format('Ymd-His');

        return ($serial > 1 ? $name.'-'.$serial : $name).'.'.self::EXTENSION;
    }

    /**
     * The time and serial a backup's name carries, or null when the name is not
     * the name of a backup of this product. Only such names are ever listed,
     * downloaded or deleted.
     *
     * @return array{time: CarbonImmutable, serial: int}|null
     */
    public static function parseName(string $name): ?array
    {
        $product = preg_quote((string) config('anvil.product'), '/');

        if (preg_match('/^anvil-'.$product.'-backup-(\d{8})-(\d{6})(?:-(\d{1,3}))?\.'.self::EXTENSION.'$/D', $name, $match) !== 1) {
            return null;
        }

        $stamp = $match[1].'-'.$match[2];
        $time = CarbonImmutable::createFromFormat('Ymd-His', $stamp, 'UTC');

        // createFromFormat() rolls impossible dates over (month 13 becomes January).
        if ($time === false || $time->format('Ymd-His') !== $stamp) {
            return null;
        }

        $serial = isset($match[3]) ? (int) $match[3] : 1;

        if (isset($match[3]) && $serial < 2) {
            return null;
        }

        return ['time' => $time, 'serial' => $serial];
    }

    /**
     * A size for people: "812 bytes", "2.3 KB", "14 MB". Worked out here and not
     * with Number::fileSize(), which needs PHP's intl extension.
     */
    public static function size(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' '.($bytes === 1 ? 'byte' : 'bytes');
        }

        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = $bytes / 1024;
        $unit = 0;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        $text = number_format($value, $value < 10 ? 1 : 0, '.', '');

        return (str_ends_with($text, '.0') ? substr($text, 0, -2) : $text).' '.$units[$unit];
    }

    /**
     * A yes-or-no setting from config('anvil.backup.<name>'). Not set, or set to
     * nothing or to something that is neither yes nor no, is the default; only
     * a clear "no" (false, 0, no, off) switches a setting off.
     */
    public static function flag(string $name, bool $default): bool
    {
        $value = config('anvil.backup.'.$name);

        if ($value === null || $value === '') {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /** Whether PHP has what a backup needs: libsodium and the zip extension. */
    public static function missingRequirement(): ?string
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push') || ! function_exists('sodium_crypto_pwhash')) {
            return 'PHP on this server has no libsodium support (the sodium extension), so backups cannot be made or opened here.';
        }

        if (! class_exists(\ZipArchive::class)) {
            return 'PHP on this server has no zip support (the zip extension), so backups cannot be made or opened here.';
        }

        return null;
    }

    /**
     * @throws BackupException
     */
    public static function requireSupport(): void
    {
        $missing = self::missingRequirement();

        if ($missing !== null) {
            throw new BackupException($missing);
        }
    }
}
