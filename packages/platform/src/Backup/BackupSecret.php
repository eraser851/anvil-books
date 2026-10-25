<?php

namespace Anvil\Platform\Backup;

use LogicException;
use SensitiveParameter;
use SodiumException;
use WeakMap;

/**
 * What seals and opens backups: a passphrase or the key from a key file.
 *
 * The value is held only in memory, is overwritten when this object goes away,
 * and cannot be printed, dumped, logged or serialized. The object itself has
 * one property, its kind. The value is kept in a private table that is keyed by
 * the object and lives in this class, so print_r(), var_dump(), var_export(),
 * json_encode() and the dumpers of Symfony and Tinker all see only the kind.
 * Serializing or copying the object is an error. The only thing done with the
 * value is turning it into the key that wraps a backup's data key
 * ({@see self::wrapKey()}).
 *
 * The parameters that carry a secret are marked as sensitive, so an exception
 * trace does not print them.
 */
final class BackupSecret
{
    public const PASSPHRASE = 'passphrase';

    public const KEY_FILE = 'keyfile';

    /** @var WeakMap<self, string>|null the values, by the object that holds them */
    private static ?WeakMap $values = null;

    private function __construct(
        private readonly string $kind,
        #[SensitiveParameter] string $material,
    ) {
        self::values()[$this] = $material;
    }

    /**
     * @throws BackupException the passphrase is too short or too long
     */
    public static function passphrase(#[SensitiveParameter] string $passphrase): self
    {
        if (mb_strlen($passphrase, 'UTF-8') < BackupFormat::MIN_PASSPHRASE_CHARS) {
            throw new BackupException('The backup passphrase is too short. Use at least '.BackupFormat::MIN_PASSPHRASE_CHARS.' characters; a few ordinary words strung together is best.');
        }

        if (strlen($passphrase) > BackupFormat::MAX_PASSPHRASE_BYTES) {
            throw new BackupException('The backup passphrase is too long.');
        }

        return new self(self::PASSPHRASE, $passphrase);
    }

    /**
     * @param  string  $key  the 32 bytes of a key file's key
     *
     * @throws BackupException
     */
    public static function keyFile(#[SensitiveParameter] string $key): self
    {
        if (strlen($key) !== SODIUM_CRYPTO_KDF_KEYBYTES) {
            throw new BackupException('The backup key is not a key of the right size.');
        }

        return new self(self::KEY_FILE, $key);
    }

    /** "passphrase" or "keyfile". */
    public function kind(): string
    {
        return $this->kind;
    }

    /**
     * The 32-byte key that wraps a backup's data key.
     *
     *  - A passphrase goes through Argon2id with the backup's own random salt.
     *  - A key file's key is run through a key-derivation function with a fixed
     *    context, so the file's key is never used as it is.
     *
     * @param  array{salt: string, opslimit: int, memlimit: int}|null  $kdf  for a passphrase: the salt and the cost
     *
     * @throws BackupException this computer cannot give the memory the passphrase needs
     */
    public function wrapKey(?array $kdf): string
    {
        $material = self::values()[$this];

        if ($this->kind === self::KEY_FILE) {
            return sodium_crypto_kdf_derive_from_key(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, 1, BackupFormat::KEY_FILE_CONTEXT, $material);
        }

        if ($kdf === null) {
            throw new LogicException('A passphrase needs its salt and cost.');
        }

        try {
            return sodium_crypto_pwhash(
                SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
                $material,
                $kdf['salt'],
                $kdf['opslimit'],
                $kdf['memlimit'],
                SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13,
            );
        } catch (SodiumException) {
            // The message of a libsodium error is not shown: it is not about anything the person can change.
            throw new BackupException(sprintf(
                'The key could not be made from the passphrase, probably because this computer cannot give it %s of memory. Use a computer with more memory to open this backup. For new backups, a lighter setting is ANVIL_BACKUP_KDF=interactive or low-memory.',
                self::mebibytes($kdf['memlimit'])
            ));
        }
    }

    public function __destruct()
    {
        $values = self::values();

        if (isset($values[$this])) {
            $value = $values[$this];
            sodium_memzero($value);
            unset($values[$this]);
        }
    }

    /** @return array{kind: string} */
    public function __debugInfo(): array
    {
        return ['kind' => $this->kind];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('A backup secret is never serialized.');
    }

    /** A copy would share the value, and wiping one would wipe the other. */
    private function __clone(): void {}

    /** @return WeakMap<self, string> */
    private static function values(): WeakMap
    {
        return self::$values ??= new WeakMap;
    }

    private static function mebibytes(int $bytes): string
    {
        return (int) round($bytes / 1048576).' MiB';
    }
}
