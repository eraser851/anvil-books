<?php

namespace Anvil\Platform;

/**
 * The application key, kept in `app.key` in the data folder, for installs that
 * do not set APP_KEY in their environment.
 *
 * Laravel encrypts cookies and sessions with this key. An install made from the
 * plain files, with no environment file, has none, so the first web request
 * makes one here, private to its owner, and every later request reads it back.
 * The desktop apps keep their key in the same file.
 *
 * A file that is already there is never replaced, even if it is damaged,
 * because a new key could not read what the old one protected.
 */
final class AppKey
{
    public const FILE = 'app.key';

    /** What a key looks like: "base64:" and 32 random bytes in base64. */
    public const PATTERN = '/^base64:[A-Za-z0-9+\/]{43}=$/D';

    /** The file holds one short line. A larger one is not ours. */
    private const MAX_BYTES = 256;

    /** Where the key file is (or will be). */
    public function path(): string
    {
        return DataDirectory::path(self::FILE);
    }

    /** Whether there is a key file, usable or not. */
    public function exists(): bool
    {
        clearstatcache(true, $this->path());

        return file_exists($this->path());
    }

    /** The saved key, or null if there is no file or it does not hold a key. */
    public function read(): ?string
    {
        $path = $this->path();

        clearstatcache(true, $path);

        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            return null;
        }

        $text = @file_get_contents($path);

        if ($text === false) {
            return null;
        }

        $key = trim($text);

        return preg_match(self::PATTERN, $key) === 1 ? $key : null;
    }

    /**
     * The saved key, made now if there is no key file. Returns null when a file
     * is there but does not hold a key: it is left as it is.
     *
     * @throws StorageException
     */
    public function readOrCreate(): ?string
    {
        if (! $this->exists()) {
            // If two requests make a key at the same moment, the first file wins
            // and both read it back.
            AtomicFile::create($this->path(), self::generate().PHP_EOL);
        }

        return $this->read();
    }

    /** A new random key. */
    public static function generate(): string
    {
        return 'base64:'.base64_encode(random_bytes(32));
    }
}
