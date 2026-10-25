<?php

namespace Anvil\Platform\Backup;

/**
 * How hard it is to turn a passphrase into a key (Argon2id, which needs a lot
 * of memory as well as time, so guessing passphrases on a graphics card or on
 * special hardware is expensive).
 *
 *     low-memory   4 passes, 16 MiB    for a very small server; weakest
 *     interactive  2 passes, 64 MiB    libsodium's "interactive" setting
 *     moderate     3 passes, 256 MiB   the default
 *     sensitive    4 passes, 1 GiB     the strongest; needs a computer with the memory
 *
 * The numbers used for a backup are written in its header, so a restore uses
 * the same ones. A restore on a computer that cannot give that much memory
 * fails with a message saying so; it never silently uses less.
 */
final class KdfParams
{
    public const DEFAULT = 'moderate';

    /** What a reader accepts from a header: never a setting that could exhaust a computer. */
    public const MIN_OPS = 1;

    public const MAX_OPS = 16;

    public const MIN_MEMORY = 8 * 1024 * 1024;

    public const MAX_MEMORY = 1024 * 1024 * 1024;

    public function __construct(
        public readonly int $opslimit,
        public readonly int $memlimit,
    ) {}

    /** @return list<string> */
    public static function profiles(): array
    {
        return ['low-memory', 'interactive', 'moderate', 'sensitive'];
    }

    /**
     * @throws BackupException the name is not one of the profiles
     */
    public static function profile(string $name): self
    {
        return match ($name) {
            'low-memory' => new self(4, 16 * 1024 * 1024),
            'interactive' => new self(SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE),
            'moderate' => new self(SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE),
            'sensitive' => new self(SODIUM_CRYPTO_PWHASH_OPSLIMIT_SENSITIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_SENSITIVE),
            default => throw new BackupException('The setting ANVIL_BACKUP_KDF must be one of: '.implode(', ', self::profiles()).'.'),
        };
    }

    /**
     * The profile named in config('anvil.backup.kdf').
     *
     * @throws BackupException
     */
    public static function fromConfig(): self
    {
        $name = config('anvil.backup.kdf');

        return self::profile(is_string($name) && $name !== '' ? $name : self::DEFAULT);
    }

    /** Whether numbers read from a header are within what a reader accepts. */
    public static function acceptable(int $opslimit, int $memlimit): bool
    {
        return $opslimit >= self::MIN_OPS && $opslimit <= self::MAX_OPS
            && $memlimit >= self::MIN_MEMORY && $memlimit <= self::MAX_MEMORY;
    }
}
