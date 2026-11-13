<?php

namespace Anvil\Platform;

use Anvil\Platform\Install\SetupOpenFile;

/**
 * The setup code: proof that the person running first-run setup controls this
 * installation, and is not just whoever reached the site first.
 *
 * The code is kept in `setup-code.txt` in the data folder. It is made the first
 * time it is needed (the first visit to the setup wizard, the desktop app's
 * first start, or the command `php artisan anvil:setup-code`) and deleted when
 * setup finishes. Only someone who can read the data folder or run commands on
 * the server can see it. The desktop app opens setup already unlocked, without
 * the code in an address or on a command line (see Install\SetupOpenFile).
 *
 * A code is sixteen characters in four groups, such as `7KQ2-M9XD-4TBW-HC3F`,
 * from an alphabet without I, L, O and U, so it is easy to read and to type:
 * 32^16 (about 10^24) possible codes. When a code is typed, case, spaces and
 * dashes do not matter, and the letters O, I and L count as 0, 1 and 1.
 */
final class SetupCode
{
    public const FILE = 'setup-code.txt';

    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const LENGTH = 16;

    private const GROUP = 4;

    /** The file holds one short line. A larger one is not ours. */
    private const MAX_BYTES = 256;

    /** Where the code file is (or will be). */
    public function path(): string
    {
        return DataDirectory::path(self::FILE);
    }

    /**
     * The code, made now if there is none yet. A damaged file is replaced,
     * because a code that cannot be read cannot be used either.
     *
     * @throws StorageException
     */
    public function current(): string
    {
        $code = $this->read();

        if ($code !== null) {
            return $code;
        }

        $line = self::format(self::generate()).PHP_EOL;

        // If two requests make a code at the same moment, the first file wins and
        // both read it back.
        if (! AtomicFile::create($this->path(), $line) && $this->read() === null) {
            AtomicFile::write($this->path(), $line);
        }

        return $this->read() ?? throw new StorageException('The setup code could not be saved in the data folder.');
    }

    /** The saved code, in groups of four, or null if there is no usable file. */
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

        $code = self::normalize($text);

        if (preg_match('/^['.self::ALPHABET.']{'.self::LENGTH.'}$/D', $code) !== 1) {
            return null;
        }

        return self::format($code);
    }

    /** Whether the typed text is the saved code. False when there is no code. */
    public function matches(#[\SensitiveParameter] string $typed): bool
    {
        $code = $this->read();

        return $code !== null && hash_equals(self::normalize($code), self::normalize($typed));
    }

    /**
     * A one-way fingerprint of the saved code, or null when there is none. A
     * session remembers this, never the code, to say the code was entered. When
     * the code changes, so does the fingerprint.
     */
    public function fingerprint(): ?string
    {
        $code = $this->read();

        return $code === null ? null : hash('sha256', 'anvil-setup-code|'.self::normalize($code));
    }

    /**
     * Delete the code file, and the one-time copy a desktop launcher may have
     * left beside it (see Install\SetupOpenFile). Setup calls this when it finishes.
     */
    public function forget(): void
    {
        $path = $this->path();

        if (is_file($path)) {
            @unlink($path);
        }

        SetupOpenFile::remove();
    }

    /** The code as typed, without spaces or dashes, in capitals, with O, I and L read as digits. */
    public static function normalize(#[\SensitiveParameter] string $typed): string
    {
        $plain = strtoupper((string) preg_replace('/[\s\-]+/', '', $typed));

        return strtr($plain, ['O' => '0', 'I' => '1', 'L' => '1']);
    }

    private static function generate(): string
    {
        $code = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    private static function format(string $code): string
    {
        return implode('-', str_split($code, self::GROUP));
    }
}
