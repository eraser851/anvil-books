<?php

namespace App\Console\Commands;

use Anvil\Platform\StorageException;
use App\Backup\BackupException;
use App\Backup\BackupOpener;
use App\Backup\BackupService;
use App\Backup\KeySource;
use App\Console\Commands\Concerns\ChoosesBackupSecret;
use App\Transfer\TransferException;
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
 * passphrase is asked for when it is not given. See App\Backup\BackupService
 * and docs/backup-restore.md.
 */
#[Signature('anvil:backup:restore {file : The backup file} {--key-file= : The key file that opens it} {--passphrase-file= : A file that holds the passphrase that opens it}')]
#[Description('Restore a backup into this install, whose database must be empty and the same version')]
class BackupRestoreCommand extends Command
{
    use ChoosesBackupSecret;

    public function handle(BackupService $backups, KeySource $keys, BackupOpener $opener): int
    {
        $file = (string) $this->argument('file');

        try {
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

        $this->newLine();
        $this->line('The backup was made '.$result->header->createdAt.'. Sign in with an account from the install it came from.');

        return self::SUCCESS;
    }
}
