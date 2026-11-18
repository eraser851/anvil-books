<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupOpener;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\KeySource;
use Anvil\Platform\Console\Commands\Concerns\ChoosesBackupSecret;
use Anvil\Platform\StorageException;
use Anvil\Platform\Transfer\TransferException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Opens a backup and checks everything in it, without restoring anything: the
 * header, the checksum of the sealed bytes, every sealed block, and then every
 * checksum and row count of the archive inside.
 *
 *   php artisan anvil:backup:verify path/to/backup.anvilbak
 *
 * Nothing is changed. It works for a backup made by another version too (that
 * is checked, and said), though only the version that made it can restore it.
 */
#[Signature('anvil:backup:verify {file : The backup file} {--key-file= : The key file that opens it} {--passphrase-file= : A file that holds the passphrase that opens it} {--checksum-only : Check only the size and the checksum of the file, which needs no key}')]
#[Description('Open a backup and check every checksum in it, without restoring anything')]
class BackupVerifyCommand extends Command
{
    use ChoosesBackupSecret;

    public function handle(BackupService $backups, KeySource $keys, BackupOpener $opener): int
    {
        $file = (string) $this->argument('file');

        if ($this->option('checksum-only')) {
            return $this->checksumOnly($backups, $file);
        }

        try {
            $secret = $this->secretFor($file, $keys, $opener);
            $result = $backups->verify($file, $secret);
        } catch (BackupException|TransferException|StorageException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'This backup is whole and every checksum in it matches: %d %s in %d %s.',
            $result->rows(),
            $result->rows() === 1 ? 'row' : 'rows',
            count($result->tables),
            count($result->tables) === 1 ? 'table' : 'tables'
        ));

        $this->components->twoColumnDetail('Made', $result->header->createdAt);
        $this->components->twoColumnDetail('Version', $result->header->appVersion ?? '(none set)');

        foreach ($result->tables as $table => $rows) {
            $this->components->twoColumnDetail($table, (string) $rows);
        }

        // The stored files, per store, each checked against its checksum (none in an install that registers no store).
        foreach ($result->storedFiles as $store => $count) {
            $this->components->twoColumnDetail('Stored files: '.$store, (string) $count);
        }

        if (! $result->sameVersion) {
            $this->newLine();
            $this->components->warn('It was made by a different version than this one, so only the version that made it can restore it.');
        }

        return self::SUCCESS;
    }

    /** The check that needs no key: the header, the size and the checksum of the sealed bytes. */
    private function checksumOnly(BackupService $backups, string $file): int
    {
        try {
            $header = $backups->checkIntact($file);
        } catch (BackupException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('This backup file is whole: its size and its checksum match its header.');
        $this->components->twoColumnDetail('Made', $header->createdAt);
        $this->components->twoColumnDetail('Needs', $header->keyType === 'passphrase' ? 'a passphrase' : 'a key file');
        $this->newLine();
        $this->line('The key was not used and nothing inside was opened, so this shows that the file arrived as it left, not that it can be restored. Run this again without --checksum-only, where you have the key, to check everything.');

        return self::SUCCESS;
    }
}
