<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupOpener;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\KeyKeeper;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\Console\Commands\Concerns\ChoosesBackupSecret;
use Anvil\Platform\StorageException;
use Anvil\Platform\Transfer\TransferException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Restores a backup into this install.
 *
 *   php artisan anvil:backup:restore path/to/backup.anvilbak
 *
 * The backup is opened and checked completely first. Then it is imported by the
 * same code as "anvil:import", with all of its refusals: the install must be
 * the same version as the one that made the backup, and its database must have
 * its tables (setup makes them, or run "php artisan migrate") and must hold no
 * rows in any table the backup carries. Nothing is ever merged into data or
 * written over it, and a refused or failed restore changes nothing.
 *
 * On a new computer, give the key with --key-file or --passphrase-file; the
 * passphrase is asked for when it is not given.
 *
 * A restore does not bring the key back, so a new install has none afterwards and
 * makes no backups until it has one; the command says so only when no key is set
 * (an update's rollback restores into the same data folder, whose key stays, and
 * then it says that new backups go on with that key). --keep-key, with --key-file, keeps that key
 * file as this install's backup key (backup.key in the data folder) once the
 * restore has worked, so new backups are sealed with the key the person already
 * has. It is off unless asked for, is refused before anything is restored when it
 * cannot be done (a passphrase, no --key-file, or a key already set), and a
 * problem with it after the restore never undoes the restore. See
 * Anvil\Platform\Backup\KeyKeeper, Anvil\Platform\Backup\BackupService and docs/backup-restore.md.
 */
#[Signature('anvil:backup:restore {file : The backup file} {--key-file= : The key file that opens it} {--passphrase-file= : A file that holds the passphrase that opens it} {--keep-key : Keep the key file given with --key-file as the backup key of this install for new backups}')]
#[Description('Restore a backup into this install, whose database must be empty and the same version')]
class BackupRestoreCommand extends Command
{
    use ChoosesBackupSecret;

    public function handle(BackupService $backups, KeySource $keys, BackupOpener $opener, KeyKeeper $keeper): int
    {
        $file = (string) $this->argument('file');
        $keep = (bool) $this->option('keep-key');

        try {
            // Before the backup is even opened: a request that cannot keep its key restores nothing.
            if ($keep) {
                $this->requireKeepable($keeper);
            }

            $secret = $this->secretFor($file, $keys, $opener);
            $result = $backups->restore($file, $secret);
        } catch (BackupException|TransferException|StorageException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $summary = $result->summary;

        $this->components->info(sprintf(
            'Restored %d %s into %d %s.',
            $summary->rows(),
            $summary->rows() === 1 ? 'row' : 'rows',
            count($summary->tables),
            count($summary->tables) === 1 ? 'table' : 'tables'
        ));

        foreach ($summary->tables as $table => $rows) {
            $this->components->twoColumnDetail($table, (string) $rows);
        }

        // The stored files, per store, each checked against its checksum (none in an install that registers no store).
        foreach ($summary->storedFiles as $store => $count) {
            $this->components->twoColumnDetail('Stored files: '.$store, (string) $count);
        }

        // Anything that was left out (a logo this server could not check).
        foreach ($summary->notes as $note) {
            $this->components->warn($note);
        }

        $this->newLine();
        $this->line('The backup was made '.$result->header->createdAt.'. Sign in with an account from the install it came from.');

        if ($keep) {
            // The restore has worked and stays. A problem here is told plainly and makes the exit code say so.
            try {
                $keeper->keep((string) $this->option('key-file'));
            } catch (BackupException $exception) {
                $this->newLine();
                $this->components->error('The restore finished, but the key file was not kept: '.$exception->getMessage());
                $this->line('This install has no backup key yet. Run "php artisan anvil:backup:key" to make one.');

                return self::FAILURE;
            }

            $this->newLine();
            $this->components->info('The key file was kept as the backup key of this install, so new backups are sealed with it.');
            $this->line('Keep your own copy of it somewhere other than this computer. Settings > Backups reminds the owner until a copy is saved.');
        } elseif ($keys->isSet()) {
            // A key the restore did not touch: an update's rollback restores into the same data folder, whose
            // backup.key stays, and an install may have its key in the environment.
            $this->line('New backups go on with this install\'s own backup key, as before the restore.');
        } else {
            $this->line('This install has no backup key yet: run "php artisan anvil:backup:key" to make one, or restore with --keep-key next time to keep the key file you used.');
        }

        return self::SUCCESS;
    }

    /**
     * --keep-key works with a key file and with nothing in the way.
     *
     * @throws BackupException
     */
    private function requireKeepable(KeyKeeper $keeper): void
    {
        $keyFile = $this->option('key-file');
        $passphraseFile = $this->option('passphrase-file');

        if (is_string($passphraseFile) && $passphraseFile !== '') {
            throw new BackupException(KeyKeeper::passphraseRefusal().' Nothing was restored.');
        }

        if (! is_string($keyFile) || $keyFile === '') {
            throw new BackupException('--keep-key keeps the key file given with --key-file=PATH, and none was given. Nothing was restored.');
        }

        $refusal = $keeper->refusal();

        if ($refusal !== null) {
            throw new BackupException($refusal.' Nothing was restored; run the command without --keep-key to restore anyway.');
        }
    }
}
