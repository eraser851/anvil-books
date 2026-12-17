<?php

namespace Anvil\Platform\Backup;

use Anvil\Platform\Transfer\ExportFormat;
use Anvil\Platform\Transfer\TransferException;
use JsonException;
use LogicException;

/**
 * Named secrets that an application carries inside its backups, and only
 * there: the "secrets" entry of a backup.
 *
 * An application registers a keeper (SealedSecretKeeper) for each secret, by
 * name, in config/anvil.php ("backup_secrets"). When a backup is made, each
 * keeper is asked for its bytes, and those it gives go into the archive as
 * data/secrets.json (see ExportFormat::SECRETS), which is then sealed with the
 * rest of the backup. When a backup is restored, the entry is read only after
 * the backup has been opened with its key and every check has passed, and each
 * keeper gets its secret back (or null) inside the import's transaction.
 *
 * An export never holds the entry: only a backup asks the keepers, and an
 * import of a plain export refuses an archive that has one. A backup made
 * without any secret is the same archive as before (export format version 2);
 * one with secrets is format version 3, which an older version of the
 * application refuses by its version, rather than restoring it without them.
 *
 * The entry is a JSON object: each secret's name and its bytes in base64,
 * names in byte order, nothing else, written exactly as encode() writes it.
 *
 *     {"vault_key":"q2Fb...="}
 *
 * Limits, so the entry cannot be made into something else: a name is a
 * lower-case word (a letter, then letters, digits and underscores, at most 32
 * characters); at most MAX_SECRETS secrets; each from 1 to MAX_SECRET_BYTES
 * bytes. Books registers no keeper.
 */
final class SealedSecrets
{
    /** The most secrets one backup carries. */
    public const MAX_SECRETS = 16;

    /** The largest secret, in bytes. A key, wrapped or not, is far smaller. */
    public const MAX_SECRET_BYTES = 4096;

    /** The largest secrets entry a reader accepts (16 secrets of 4 KiB in base64, with their names, fit well inside). */
    public const MAX_ENTRY_BYTES = 131072;

    /** Whether a text can be the name of a secret. */
    public static function isName(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $name) === 1;
    }

    /**
     * Every registered keeper, by name, in name order.
     *
     * @return array<string, SealedSecretKeeper>
     *
     * @throws LogicException the configuration is wrong (a mistake in the product, not something a person can fix)
     */
    public static function keepers(): array
    {
        $configured = config('anvil.backup_secrets', []);

        if ($configured === null) {
            return [];
        }

        if (! is_array($configured) || count($configured) > self::MAX_SECRETS) {
            throw new LogicException('anvil.backup_secrets must be a list of at most '.self::MAX_SECRETS.' keepers by name.');
        }

        $keepers = [];

        foreach ($configured as $name => $class) {
            $name = (string) $name;

            if (! self::isName($name)) {
                throw new LogicException('A backup secret has a name that cannot be used: '.$name.'.');
            }

            $keeper = is_string($class) && $class !== '' ? app($class) : $class;

            if (! $keeper instanceof SealedSecretKeeper) {
                throw new LogicException('The keeper of the backup secret "'.$name.'" must implement '.SealedSecretKeeper::class.'.');
            }

            $keepers[$name] = $keeper;
        }

        ksort($keepers, SORT_STRING);

        return $keepers;
    }

    /**
     * Ask every keeper for its secret, for a backup being made now.
     *
     * @return array<string, string> name => bytes, in name order; keepers with nothing to carry are left out
     *
     * @throws LogicException a keeper gave something that is not a secret
     */
    public static function gather(): array
    {
        $secrets = [];

        foreach (self::keepers() as $name => $keeper) {
            $secret = $keeper->secretForBackup();

            if ($secret === null) {
                continue;
            }

            self::requireSecret($name, $secret);
            $secrets[$name] = $secret;
        }

        return $secrets;
    }

    /**
     * The secrets entry for these secrets.
     *
     * @param  array<string, string>  $secrets  name => bytes (at least one)
     *
     * @throws LogicException there are none, too many, or one is not a secret
     */
    public static function encode(#[\SensitiveParameter] array $secrets): string
    {
        if ($secrets === [] || count($secrets) > self::MAX_SECRETS) {
            throw new LogicException('A secrets entry holds from 1 to '.self::MAX_SECRETS.' secrets.');
        }

        $encoded = [];

        foreach ($secrets as $name => $secret) {
            $name = (string) $name;

            if (! self::isName($name)) {
                throw new LogicException('A backup secret has a name that cannot be used: '.$name.'.');
            }

            if (! is_string($secret)) {
                throw new LogicException('The backup secret "'.$name.'" is not a byte string.');
            }

            self::requireSecret($name, $secret);
            $encoded[$name] = base64_encode($secret);
        }

        ksort($encoded, SORT_STRING);

        return json_encode((object) $encoded, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * Read a secrets entry back. Nothing in it is trusted: it must be exactly
     * what encode() writes, within the limits.
     *
     * @return array<string, string> name => bytes, in name order
     *
     * @throws TransferException the entry is damaged
     */
    public static function decode(#[\SensitiveParameter] string $entry): array
    {
        if (strlen($entry) > self::MAX_ENTRY_BYTES) {
            throw self::damaged('it is larger than it may be');
        }

        try {
            $data = json_decode($entry, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::damaged('it is not valid JSON');
        }

        if (! is_array($data) || $data === [] || array_is_list($data)) {
            throw self::damaged('it is not a list of secrets by name');
        }

        if (count($data) > self::MAX_SECRETS) {
            throw self::damaged('it holds more secrets than a backup carries');
        }

        $secrets = [];

        foreach ($data as $name => $value) {
            $name = (string) $name;

            if (! self::isName($name)) {
                throw self::damaged('a secret has a name that cannot be one');
            }

            $bytes = is_string($value) ? base64_decode($value, true) : false;

            if ($bytes === false || base64_encode($bytes) !== $value) {
                throw self::damaged('the secret "'.$name.'" is not base64');
            }

            if ($bytes === '' || strlen($bytes) > self::MAX_SECRET_BYTES) {
                throw self::damaged('the secret "'.$name.'" is empty or larger than a secret may be');
            }

            $secrets[$name] = $bytes;
        }

        // Exactly as written: names in order, nothing added, so one entry has one form.
        if (! hash_equals(self::encode($secrets), $entry)) {
            throw self::damaged('it is not written the way a backup writes it');
        }

        ksort($secrets, SORT_STRING);

        return $secrets;
    }

    /**
     * The keepers that take these secrets back in a restore. Refuses, before
     * anything is changed, a backup that carries a secret this install has no
     * keeper for: restoring it without that secret would quietly lose it.
     *
     * @param  array<string, string>  $secrets  name => bytes, from the backup
     * @return array<string, SealedSecretKeeper>
     *
     * @throws BackupException
     */
    public static function keepersFor(array $secrets): array
    {
        $keepers = self::keepers();

        foreach (array_keys($secrets) as $name) {
            if (! isset($keepers[$name])) {
                throw new BackupException(sprintf(
                    'This backup holds a secret of a kind ("%s") that this version of %s does not keep, so nothing was restored. Restore it with the version that made it.',
                    $name,
                    config('anvil.name')
                ));
            }
        }

        return $keepers;
    }

    /** Overwrite the bytes of every secret in a list, once it is no longer needed. */
    public static function forget(array &$secrets): void
    {
        foreach ($secrets as $name => $secret) {
            if (is_string($secret) && $secret !== '') {
                sodium_memzero($secrets[$name]);
            }
        }

        $secrets = [];
    }

    private static function requireSecret(string $name, #[\SensitiveParameter] string $secret): void
    {
        if ($secret === '' || strlen($secret) > self::MAX_SECRET_BYTES) {
            throw new LogicException('The backup secret "'.$name.'" must be from 1 to '.self::MAX_SECRET_BYTES.' bytes.');
        }
    }

    private static function damaged(string $what): TransferException
    {
        return new TransferException('The secrets in this backup ('.ExportFormat::SECRETS.') are damaged ('.$what.'), so nothing was restored.');
    }
}
