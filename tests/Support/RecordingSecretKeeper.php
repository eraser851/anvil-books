<?php

namespace Tests\Support;

use Anvil\Platform\Backup\SealedSecretKeeper;
use Anvil\Platform\Transfer\FileChanges;
use Illuminate\Database\Connection;
use Throwable;

/**
 * A keeper of a backup secret that exists only in the tests (Books keeps none):
 * it gives what a test tells it to give, and writes down everything a restore
 * hands it, with what the restore looked like at that moment.
 *
 * Register it with config(['anvil.backup_secrets' => ['vault_key' => RecordingSecretKeeper::class]]).
 * State is static (the container makes a new instance each time) and is reset
 * by reset(), which the tests call in setUp.
 */
final class RecordingSecretKeeper implements SealedSecretKeeper
{
    /** What secretForBackup() gives. */
    public static ?string $give = null;

    /** How many times a backup asked. */
    public static int $asked = 0;

    /**
     * What each restoreSecret() call was handed, and what the restore looked like then.
     *
     * @var list<array{secret: string|null, connection: string|null, transaction_level: int, users: int}>
     */
    public static array $received = [];

    /** A file restoreSecret() writes through the FileChanges, when set. */
    public static ?string $writeFile = null;

    /** Thrown by restoreSecret() after it has written down the call (and the file), when set. */
    public static ?Throwable $failWith = null;

    public static function reset(): void
    {
        self::$give = null;
        self::$asked = 0;
        self::$received = [];
        self::$writeFile = null;
        self::$failWith = null;
    }

    public function secretForBackup(): ?string
    {
        self::$asked++;

        return self::$give;
    }

    public function restoreSecret(#[\SensitiveParameter] ?string $secret, Connection $database, FileChanges $files): void
    {
        self::$received[] = [
            'secret' => $secret,
            'connection' => $database->getName(),
            'transaction_level' => $database->transactionLevel(),
            'users' => $database->table('users')->count(),
        ];

        if (self::$writeFile !== null) {
            $files->write(self::$writeFile, 'restored '.bin2hex($secret ?? '')."\n");
        }

        if (self::$failWith !== null) {
            throw self::$failWith;
        }
    }
}
