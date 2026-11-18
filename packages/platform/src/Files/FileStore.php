<?php

namespace Anvil\Platform\Files;

use Anvil\Platform\DataDirectory;
use Anvil\Platform\StorageException;

/**
 * One folder of stored files in the data folder, kept by content: each file is
 * named by the SHA-256 of its bytes (64 lower-case hexadecimal digits), so the
 * same bytes are stored once, and a file's name is its own checksum.
 *
 * A product registers its stores in config/anvil.php (see FileStores and
 * docs/shared-platform.md, "Stored files"); an export and a backup carry every
 * file in every registered store, and an import or a restore puts each back and
 * checks it against its name. What the files are, which rows use them, and when
 * one may be deleted is the product's own business: this class only keeps
 * bytes.
 *
 *  - A file is written under a temporary name in the same folder, its checksum
 *    worked out while it is written, and renamed to that checksum only when it
 *    is whole, so a reader never sees half a file under a checksum name.
 *  - Files are private to their owner (mode 0600), the folder too (0700).
 *  - The folder is never inside public/: it is in the data folder.
 *  - Only names that are a checksum are ever listed, read or deleted; anything
 *    else in the folder is left alone.
 */
final class FileStore
{
    /** Temporary files of a write in progress start with this. */
    public const TEMPORARY_PREFIX = '.anvil-file-';

    /** A leftover temporary file older than this (seconds) is deleted by the next write. */
    private const STALE_AFTER = 3600;

    /** Bytes copied at a time. */
    private const CHUNK = 65536;

    public function __construct(
        public readonly string $name,
        public readonly int $maxBytes,
    ) {}

    /** Whether a text is a checksum name: 64 lower-case hexadecimal digits. */
    public static function isHash(string $text): bool
    {
        return preg_match('/^[0-9a-f]{64}$/D', $text) === 1;
    }

    /** The folder, in the data folder, named as the store is. */
    public function folder(): string
    {
        return DataDirectory::path($this->name);
    }

    /**
     * Where the file with this checksum is (or would be).
     *
     * @throws StorageException the text is not a checksum
     */
    public function path(string $hash): string
    {
        if (! self::isHash($hash)) {
            throw new StorageException('A stored file was asked for by a name that is not a checksum.');
        }

        return $this->folder().DIRECTORY_SEPARATOR.$hash;
    }

    /** Whether a file with this checksum is stored. */
    public function has(string $hash): bool
    {
        if (! self::isHash($hash)) {
            return false;
        }

        $path = $this->path($hash);
        clearstatcache(true, $path);

        return is_file($path);
    }

    /** Whether the stored file with this checksum is there and its bytes still have that checksum. */
    public function matches(string $hash): bool
    {
        return $this->has($hash) && hash_equals($hash, (string) @hash_file('sha256', $this->path($hash)));
    }

    /**
     * The checksums of every stored file, sorted. Names that are not a
     * checksum (temporary files, anything put there by hand) are left out.
     *
     * @return list<string>
     */
    public function hashes(): array
    {
        $hashes = [];

        // Not glob(): a folder name with brackets in it would be read as a pattern.
        foreach (@scandir($this->folder()) ?: [] as $name) {
            if (self::isHash($name) && is_file($this->folder().DIRECTORY_SEPARATOR.$name)) {
                $hashes[] = $name;
            }
        }

        sort($hashes, SORT_STRING);

        return $hashes;
    }

    /**
     * Store bytes and return their checksum. Bytes that are stored already are
     * not written again.
     *
     * @throws StorageException the bytes are larger than the store keeps, or cannot be written
     */
    public function put(string $contents): string
    {
        $stream = fopen('php://temp', 'w+b');

        if ($stream === false) {
            throw new StorageException('A stored file could not be written.');
        }

        try {
            fwrite($stream, $contents);
            rewind($stream);

            return $this->putStream($stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Store the bytes read from a stream, up to its end, and return their
     * checksum.
     *
     *  - More than the store's limit is refused, and nothing is kept, unless
     *    $limited is false: a restore puts back what a backup holds, whatever
     *    today's limit is, because the file was stored under the limit of its
     *    day (the limit is for new files only).
     *  - With $expected, bytes whose checksum is not $expected are refused,
     *    and nothing is kept: this is how a restore checks each file.
     *  - When a file with that checksum is stored already and still matches
     *    it, the new copy is dropped. One that no longer matches (damaged on
     *    disk) is replaced by the good copy.
     *
     * @param  resource  $stream
     * @param  bool|null  $created  set to whether a new file was put in the store
     * @param  bool  $limited  whether the store's limit applies (false for a restore or an import)
     *
     * @throws StorageException
     */
    public function putStream($stream, ?string $expected = null, ?bool &$created = null, bool $limited = true): string
    {
        $created = false;

        if ($expected !== null && ! self::isHash($expected)) {
            throw new StorageException('A stored file was given a checksum that is not 64 hexadecimal digits.');
        }

        $folder = $this->prepareFolder();
        $this->sweepStale();

        $temporary = $folder.DIRECTORY_SEPARATOR.self::TEMPORARY_PREFIX.bin2hex(random_bytes(8)).'.tmp';

        $previous = umask(0077);

        try {
            $handle = @fopen($temporary, 'xb');
        } finally {
            umask($previous);
        }

        if ($handle === false) {
            throw new StorageException('A stored file could not be written to the data folder. Check that this site may write to it.');
        }

        $context = hash_init('sha256');
        $bytes = 0;

        try {
            try {
                while (! feof($stream)) {
                    $chunk = fread($stream, self::CHUNK);

                    if ($chunk === false) {
                        throw new StorageException('A stored file could not be read.');
                    }

                    if ($chunk === '') {
                        continue;
                    }

                    $bytes += strlen($chunk);

                    if ($limited && $bytes > $this->maxBytes) {
                        throw new StorageException('A stored file is larger than the '.$this->name.' store keeps.');
                    }

                    hash_update($context, $chunk);

                    if (@fwrite($handle, $chunk) !== strlen($chunk)) {
                        throw new StorageException('A stored file could not be written to the data folder. Check that there is free space.');
                    }
                }

                if (! @fflush($handle) || ! @fsync($handle)) {
                    throw new StorageException('A stored file could not be written to the data folder. Check that there is free space.');
                }
            } finally {
                @fclose($handle);
            }

            $hash = hash_final($context);

            if ($expected !== null && ! hash_equals($expected, $hash)) {
                throw new StorageException('A stored file does not match its checksum, so it was not kept.');
            }

            @chmod($temporary, 0600);

            if ($this->matches($hash)) {
                return $hash;
            }

            if (! @rename($temporary, $this->path($hash))) {
                throw new StorageException('A stored file could not be put in place in the data folder. Check that this site may write to it.');
            }

            $created = true;

            return $hash;
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * Store a copy of a file and return its checksum.
     *
     * @throws StorageException
     */
    public function putFile(string $source): string
    {
        $stream = @fopen($source, 'rb');

        if ($stream === false) {
            throw new StorageException('A file to store could not be read.');
        }

        try {
            return $this->putStream($stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * The bytes of a stored file, or null when none has that checksum.
     *
     * @throws StorageException the file is there but cannot be read
     */
    public function read(string $hash): ?string
    {
        if (! $this->has($hash)) {
            return null;
        }

        $contents = @file_get_contents($this->path($hash));

        if ($contents === false) {
            throw new StorageException('A stored file could not be read.');
        }

        return $contents;
    }

    /** Delete the file with this checksum, if it is stored. Returns whether one was deleted. */
    public function delete(string $hash): bool
    {
        if (! $this->has($hash)) {
            return false;
        }

        return @unlink($this->path($hash));
    }

    /** Delete temporary files of writes that never finished, once they are an hour old. */
    public function sweepStale(): void
    {
        $folder = $this->folder();

        foreach (@scandir($folder) ?: [] as $name) {
            $path = $folder.DIRECTORY_SEPARATOR.$name;

            if (str_starts_with($name, self::TEMPORARY_PREFIX) && is_file($path) && (int) @filemtime($path) < time() - self::STALE_AFTER) {
                @unlink($path);
            }
        }
    }

    /** @throws StorageException */
    private function prepareFolder(): string
    {
        $folder = $this->folder();

        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new StorageException('The folder for stored files could not be created in the data folder.');
        }

        return $folder;
    }
}
