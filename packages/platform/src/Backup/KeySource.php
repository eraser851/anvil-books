<?php

namespace Anvil\Platform\Backup;

use Anvil\Platform\DataDirectory;

/**
 * Where the backup passphrase or key comes from, and the secret itself.
 *
 * In this order, and the first that is set wins (the others are ignored, and
 * the Backups page says so):
 *
 *  1. ANVIL_BACKUP_PASSPHRASE: the passphrase, in the environment;
 *  2. ANVIL_BACKUP_PASSPHRASE_FILE: a file that holds the passphrase;
 *  3. ANVIL_BACKUP_KEY_FILE: a key file somewhere else;
 *  4. backup.key in the data folder, when it exists: the default.
 *
 * Nothing is ever made or chosen silently: with none of these, backups do not
 * run, and the page and the commands say how to make a key file. A key that is
 * generated for you and left next to the backups would look like protection and
 * give none, because a backup is for the day the computer is gone and the key
 * with it.
 *
 * The value is read only when a backup is sealed or opened, is held in a
 * BackupSecret (which cannot be printed or logged), and is never written
 * anywhere. {@see self::describe()} tells the Backups page where the key comes
 * from and whether it can be used, without ever returning the value.
 */
final class KeySource
{
    public const PASSPHRASE_SETTING = 'ANVIL_BACKUP_PASSPHRASE';

    public const PASSPHRASE_FILE_SETTING = 'ANVIL_BACKUP_PASSPHRASE_FILE';

    public const KEY_FILE_SETTING = 'ANVIL_BACKUP_KEY_FILE';

    /** A passphrase file is a line of text. A bigger one is not ours. */
    private const MAX_PASSPHRASE_FILE_BYTES = 4096;

    /** The key file used when the environment names none. */
    public function defaultKeyFilePath(): string
    {
        return DataDirectory::path(BackupFormat::KEY_FILE);
    }

    /**
     * The secret to seal new backups with, or to open backups with when the
     * person has not named a key.
     *
     * @throws BackupException there is none, or the one that is set cannot be used
     */
    public function resolve(): BackupSecret
    {
        $source = $this->source();

        if ($source === null) {
            throw new BackupException(
                'No backup key is set, so no backup was made. Run "php artisan anvil:backup:key" to make a key file, or set '
                .self::PASSPHRASE_SETTING.' (or '.self::PASSPHRASE_FILE_SETTING.' or '.self::KEY_FILE_SETTING.'). Then keep a copy of the key somewhere other than this computer.'
            );
        }

        return match ($source['kind']) {
            'passphrase' => BackupSecret::passphrase((string) config('anvil.backup.passphrase')),
            'passphrase file' => self::fromPassphraseFile($source['path']),
            default => self::fromKeyFile($source['path']),
        };
    }

    /**
     * A secret from a key file anywhere.
     *
     * @throws BackupException
     */
    public static function fromKeyFile(string $path): BackupSecret
    {
        $key = BackupKeyFile::read($path);

        try {
            return BackupSecret::keyFile($key);
        } finally {
            sodium_memzero($key);
        }
    }

    /**
     * A secret from a file that holds a passphrase. One line break at the end is not part of it.
     *
     * @throws BackupException
     */
    public static function fromPassphraseFile(string $path): BackupSecret
    {
        clearstatcache(true, $path);

        if (! is_file($path) || ! is_readable($path)) {
            throw new BackupException('The passphrase file could not be found or read.');
        }

        $size = filesize($path);

        if ($size === false || $size > self::MAX_PASSPHRASE_FILE_BYTES) {
            throw new BackupException('The passphrase file is not a file that holds a passphrase.');
        }

        $text = @file_get_contents($path);

        if ($text === false) {
            throw new BackupException('The passphrase file could not be read.');
        }

        // A file saved as "Unicode" by some editors is UTF-16, which is not the passphrase that was typed.
        if (str_starts_with($text, "\xFF\xFE") || str_starts_with($text, "\xFE\xFF") || str_contains($text, "\0")) {
            throw new BackupException('The passphrase file is saved as UTF-16 (a "Unicode" file in some editors). Save it again as plain text, UTF-8, and try again.');
        }

        // A byte order mark at the start (PowerShell and Notepad add one to a UTF-8 file) is not part of the passphrase.
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        try {
            return BackupSecret::passphrase(preg_replace('/\r?\n\z/', '', $text) ?? $text);
        } finally {
            sodium_memzero($text);
        }
    }

    /**
     * What the Backups page shows about the key: where it comes from and
     * whether it is usable. Never the value.
     *
     * @return array{
     *     set: bool,
     *     kind: string|null,
     *     label: string|null,
     *     path: string|null,
     *     problem: string|null,
     *     ignored: list<string>,
     *     canCreate: bool,
     *     defaultPath: string
     * }
     */
    public function describe(): array
    {
        $source = $this->source();
        $default = $this->defaultKeyFilePath();

        $status = [
            'set' => $source !== null,
            'kind' => null,
            'label' => null,
            'path' => null,
            'problem' => null,
            'ignored' => [],
            'canCreate' => $source === null && ! is_file($default),
            'defaultPath' => $default,
        ];

        if ($source === null) {
            return $status;
        }

        $status['kind'] = $source['kind'] === 'passphrase' || $source['kind'] === 'passphrase file' ? 'passphrase' : 'key file';
        $status['label'] = $source['label'];
        $status['path'] = $source['path'];
        $status['ignored'] = $source['ignored'];

        // Try it, and let go of it at once.
        try {
            $this->resolve();
        } catch (BackupException $exception) {
            $status['problem'] = $exception->getMessage();
        }

        return $status;
    }

    /**
     * Whether a key is set at all: a setting, or the key file's presence. Nothing
     * is read or tried, so it is cheap enough for every page (the sidebar's backup
     * line); describe() says whether it can be used.
     */
    public function isSet(): bool
    {
        return $this->source() !== null;
    }

    /**
     * Which of the four places is in use.
     *
     * @return array{kind: string, label: string, path: string|null, ignored: list<string>}|null
     */
    private function source(): ?array
    {
        $found = [];

        $passphrase = config('anvil.backup.passphrase');

        if (is_string($passphrase) && $passphrase !== '') {
            $found[] = ['kind' => 'passphrase', 'label' => 'The passphrase in the setting '.self::PASSPHRASE_SETTING, 'path' => null];
        }

        $passphraseFile = config('anvil.backup.passphrase_file');

        if (is_string($passphraseFile) && $passphraseFile !== '') {
            $found[] = ['kind' => 'passphrase file', 'label' => 'The passphrase in the file named by '.self::PASSPHRASE_FILE_SETTING, 'path' => $passphraseFile];
        }

        $keyFile = config('anvil.backup.key_file');

        if (is_string($keyFile) && $keyFile !== '') {
            $found[] = ['kind' => 'key file', 'label' => 'The key file named by '.self::KEY_FILE_SETTING, 'path' => $keyFile];
        } elseif (is_file($this->defaultKeyFilePath())) {
            $found[] = ['kind' => 'key file', 'label' => 'The key file '.BackupFormat::KEY_FILE.' in the data folder', 'path' => $this->defaultKeyFilePath()];
        }

        if ($found === []) {
            return null;
        }

        $first = array_shift($found);

        return [
            'kind' => $first['kind'],
            'label' => $first['label'],
            'path' => $first['path'],
            'ignored' => array_map(static fn (array $other): string => $other['label'], $found),
        ];
    }
}
