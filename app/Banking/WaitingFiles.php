<?php

namespace App\Banking;

use Anvil\Core\Clock;
use Anvil\Platform\AtomicFile;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\StorageException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Where a statement file waits while a person answers what it needs and checks
 * its lines (the bank import plan's section B, T4): the folder `bank-import`
 * of the data folder, for 24 hours at most.
 *
 * The folder is outside public/ and is no file store, so no page serves it and
 * no export or backup carries it. Each file is one encrypted with the
 * application's key, its name, account and person inside, so the folder shows
 * nothing but how many wait and since when. It is opened only by the person
 * who gave it. It goes when it is imported, cancelled or refused; what is left
 * goes with the next file given, and with the hourly schedule where one runs.
 */
final class WaitingFiles
{
    public const FOLDER = 'bank-import';

    public const HOURS = 24;

    /** The moment it was put there, in hexadecimal, and 16 random bytes. */
    private const ID = '/\A([0-9a-f]{8})[0-9a-f]{32}\z/';

    /** @throws StorageException */
    public function put(int $accountId, string $name, string $bytes): WaitingFile
    {
        $this->sweep();

        $id = sprintf('%08x', Clock::utc()->getTimestamp()).bin2hex(random_bytes(16));
        AtomicFile::write($this->path($id), Crypt::encrypt(['account' => $accountId, 'person' => auth()->id(), 'name' => $name, 'bytes' => $bytes]));

        return new WaitingFile($id, $accountId, $name, $bytes);
    }

    /** The file, or null when it is gone, too old, another person's, or not what this install wrote. */
    public function find(string $id): ?WaitingFile
    {
        if (! self::isFresh($id) || ! is_file($this->path($id))) {
            return null;
        }

        try {
            $held = Crypt::decrypt((string) @file_get_contents($this->path($id)));
        } catch (DecryptException) {
            return null;
        }

        return is_array($held) && $held['person'] === auth()->id() ? new WaitingFile($id, $held['account'], $held['name'], $held['bytes']) : null;
    }

    public function forget(string $id): void
    {
        if (preg_match(self::ID, $id) === 1) {
            @unlink($this->path($id));
        }
    }

    /** Delete every file that has waited 24 hours, and what a write that was cut off left. Returns how many went. */
    public function sweep(): int
    {
        $folder = DataDirectory::path(self::FOLDER);
        $gone = 0;

        foreach (@scandir($folder) ?: [] as $name) {
            $path = $folder.DIRECTORY_SEPARATOR.$name;
            $old = preg_match(self::ID, $name) === 1
                ? ! self::isFresh($name)
                : str_ends_with($name, '.tmp') && (int) @filemtime($path) < time() - 3600;

            $gone += $old && is_file($path) && @unlink($path) ? 1 : 0;
        }

        return $gone;
    }

    private static function isFresh(string $id): bool
    {
        return preg_match(self::ID, $id, $match) === 1 && hexdec($match[1]) > Clock::utc()->getTimestamp() - self::HOURS * 3600;
    }

    private function path(string $id): string
    {
        return DataDirectory::path(self::FOLDER.DIRECTORY_SEPARATOR.$id);
    }
}
