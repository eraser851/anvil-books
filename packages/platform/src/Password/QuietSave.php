<?php

namespace Anvil\Platform\Password;

use Anvil\Platform\StorageException;
use Closure;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Database\LostConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * Runs the statements that carry a password's hash, a remember token or the digest of a
 * one-time pass, and keeps what they carry out of the log.
 *
 * Laravel's exception for a statement that failed has the whole statement in its message,
 * values included, and that message goes to the log, and to the terminal when a command
 * runs. Here the log gets what was being done, the account's number and the database's
 * own error number; whoever asked gets a StorageException with plain words and without
 * the first exception behind it. A failed commit is treated the same. Anything that is not
 * the database's goes on as it is.
 */
final class QuietSave
{
    /**
     * In one transaction, tried again when the database says two of them were in each other's way.
     * When the connection is lost during the commit, nobody can tell whether it was saved, and
     * the StorageException says so (mayBeSaved()).
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws StorageException
     */
    public static function inTransaction(string $event, ?int $userId, Closure $work): mixed
    {
        $committing = false;

        return self::run($event, $userId, static function () use ($work, &$committing): mixed {
            try {
                return DB::transaction(static function () use ($work, &$committing): mixed {
                    $committing = false;
                    $result = $work();
                    $committing = true;

                    return $result;
                }, 3);
            } catch (Throwable $exception) {
                self::endTheTransaction();

                throw $exception;
            }
        }, static function (Throwable $exception) use (&$committing): bool {
            return $committing && self::lostTheConnection($exception);
        });
    }

    /**
     * After a commit that failed, Laravel counts the transaction as over, and the database may
     * still have it open. What this request writes next (its session, with the words for the
     * person) would then be lost with it, and what it reads would be the password that was not saved.
     */
    private static function endTheTransaction(): void
    {
        try {
            if (DB::transactionLevel() === 0 && DB::getPdo()->inTransaction()) {
                DB::getPdo()->rollBack();
            }
        } catch (Throwable) {
            // The connection is gone, and the transaction with it.
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  (Closure(Throwable): bool)|null  $mayBeSaved  whether it may have been saved all the same; never, without it
     * @return T
     *
     * @throws StorageException
     */
    public static function run(string $event, ?int $userId, Closure $work, ?Closure $mayBeSaved = null): mixed
    {
        try {
            return $work();
        } catch (Throwable $exception) {
            $code = self::databaseCode($exception);

            if ($code === null) {
                throw $exception;
            }

            $unsure = $mayBeSaved !== null && $mayBeSaved($exception);
        }

        // Outside the catch, so that nothing of the first exception travels with the new one.
        Log::error('The database refused to save something about a password.', ['event' => $event, 'user' => $userId, 'code' => $code, 'may_be_saved' => $unsure]);

        if ($unsure) {
            throw new StorageException('The connection to the database was lost while the password was being saved. It may not have been saved. Try the new password first.', StorageException::MAY_BE_SAVED);
        }

        throw new StorageException('It could not be saved. Check that the database can be written to, then try again.');
    }

    private static function lostTheConnection(Throwable $exception): bool
    {
        for ($at = $exception; $at !== null; $at = $at->getPrevious()) {
            if ($at instanceof LostConnectionException || (new LostConnectionDetector)->causedByLostConnection($at)) {
                return true;
            }
        }

        return false;
    }

    /** The driver's own number for what went wrong; null when it was not the database, here or behind this exception. */
    private static function databaseCode(Throwable $exception): int|string|null
    {
        $code = null;

        for ($at = $exception; $at !== null; $at = $at->getPrevious()) {
            if ($at instanceof PDOException) {
                $code = $at->errorInfo[1] ?? $code ?? $at->getCode();
            } elseif ($at instanceof LostConnectionException) {
                $code ??= 'connection lost';
            }
        }

        // A code is a number or a short SQLSTATE. Anything else could be words from the statement.
        return $code === null || is_int($code) || preg_match('/^[A-Za-z0-9 ]{1,20}$/D', (string) $code) === 1 ? $code : 'unknown';
    }
}
