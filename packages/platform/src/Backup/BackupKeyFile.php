<?php

namespace Anvil\Platform\Backup;

use Anvil\Platform\AtomicFile;
use Anvil\Platform\StorageException;

/**
 * The backup key file: a short text file that holds a random 256-bit key.
 *
 *     # Anvil Books backup key. ...
 *     anvil-backup-key:1:BASE64
 *
 * Lines that start with # are comments. The key line is the text
 * "anvil-backup-key:1:" and the 32 key bytes in base64. The file is made
 * private to its owner (mode 0600 where the platform has modes) and is never
 * replaced. It is plain text on purpose: it can be opened in any editor and
 * pasted into a password manager, which is the way to keep a copy somewhere
 * other than the computer it protects.
 */
final class BackupKeyFile
{
    public const PREFIX = 'anvil-backup-key:1:';

    /** The file is a few short lines. A bigger one is not ours. */
    private const MAX_BYTES = 1024;

    /** A new key file's text. */
    public static function newContents(): string
    {
        $key = random_bytes(SODIUM_CRYPTO_KDF_KEYBYTES);

        try {
            return self::contentsFor($key);
        } finally {
            sodium_memzero($key);
        }
    }

    /**
     * The text of a key file that holds this key: always the same lines, so a key
     * that is kept from a file somebody uploaded is written out as this app writes
     * its own, and nothing else in the uploaded file (comments, a byte order mark)
     * is carried over.
     */
    public static function contentsFor(#[\SensitiveParameter] string $key): string
    {
        return implode("\n", [
            '# '.config('anvil.name').' backup key.',
            '# Anyone who has this file can open your backups, and without it no backup can be opened, not even by you.',
            '# Keep a copy somewhere other than this computer, for example in a password manager.',
            '# Do not change this file.',
            self::PREFIX.base64_encode($key),
        ])."\n";
    }

    /**
     * Make a key file at $path. Returns false, and changes nothing, when a file is already there.
     *
     * @throws BackupException the file could not be written
     */
    public static function create(string $path): bool
    {
        return self::write($path, self::newContents());
    }

    /**
     * Make a key file at $path that holds this key, the way {@see self::create()} does: private to
     * its owner, never replacing a file. Returns false, and changes nothing, when a file is already there.
     *
     * @throws BackupException the file could not be written
     */
    public static function createFrom(string $path, #[\SensitiveParameter] string $key): bool
    {
        return self::write($path, self::contentsFor($key));
    }

    /**
     * @throws BackupException
     */
    private static function write(string $path, #[\SensitiveParameter] string $contents): bool
    {
        try {
            return AtomicFile::create($path, $contents);
        } catch (StorageException) {
            throw new BackupException('The key file could not be written. Check that this site may write to the folder.');
        }
    }

    /**
     * The 32 key bytes in a key file.
     *
     * @throws BackupException the file is missing, too big, or does not hold exactly one key
     */
    public static function read(string $path): string
    {
        clearstatcache(true, $path);

        if (! is_file($path) || ! is_readable($path)) {
            throw new BackupException('The backup key file could not be found or read.');
        }

        $size = filesize($path);

        if ($size === false || $size > self::MAX_BYTES) {
            throw new BackupException('The backup key file is not a key file.');
        }

        $text = @file_get_contents($path);

        if ($text === false) {
            throw new BackupException('The backup key file could not be read.');
        }

        return self::parse($text);
    }

    /**
     * @throws BackupException
     */
    public static function parse(#[\SensitiveParameter] string $text): string
    {
        // A byte order mark at the start (some editors add one to a UTF-8 file) is not part of the key.
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        $key = null;

        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if ($key !== null || ! str_starts_with($line, self::PREFIX)) {
                throw new BackupException('The backup key file is not a key file, or holds more than one key.');
            }

            $decoded = base64_decode(substr($line, strlen(self::PREFIX)), true);

            if ($decoded === false || strlen($decoded) !== SODIUM_CRYPTO_KDF_KEYBYTES) {
                throw new BackupException('The backup key file does not hold a key of the right size. It may have been changed or cut short.');
            }

            $key = $decoded;
        }

        if ($key === null) {
            throw new BackupException('The backup key file does not hold a key.');
        }

        return $key;
    }
}
