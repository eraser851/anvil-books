<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupKeyFile;
use Anvil\Platform\Backup\BackupKeyState;
use Anvil\Platform\Backup\KeySource;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Makes the backup key file, backup.key in the data folder: a random 256-bit
 * key in a short text file, private to its owner. It does nothing when a key is
 * already set (by the environment or by an earlier key file) and never replaces
 * a file. The key is not printed.
 *
 *   php artisan anvil:backup:key
 *
 * Then keep a copy of the file somewhere other than this computer: a backup can
 * be opened only with its key. The owner can download a copy from Settings >
 * Backups (after typing their password), and is reminded there and on the home
 * page until they confirm that a copy is saved.
 */
#[Signature('anvil:backup:key')]
#[Description('Make the backup key file in the data folder, if no backup key is set')]
class BackupKeyCommand extends Command
{
    public function handle(KeySource $keys, BackupKeyState $state): int
    {
        $status = $keys->describe();

        if ($status['set']) {
            $this->components->error('A backup key is already set ('.lcfirst((string) $status['label']).'), so no new one was made and nothing was changed.');

            return self::FAILURE;
        }

        try {
            $made = BackupKeyFile::create($status['defaultPath']);
        } catch (BackupException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if (! $made) {
            $this->components->error('There is already a file at '.$status['defaultPath'].', so no new key was made and the file was not replaced.');

            return self::FAILURE;
        }

        // The owner is reminded in the app until they say a copy is saved. Not being able to write that note is no reason to fail.
        $state->noteMade();

        $this->components->info('Made a backup key file.');
        $this->line('The file is '.$status['defaultPath']);
        $this->newLine();
        $this->components->warn('Keep a copy of this file somewhere other than this computer, for example in a password manager (it is a short text file). A backup can be opened only with this key, and a key kept only beside the backups protects them only from someone who has the backups alone. If the computer is lost and so is the key, the backups cannot be opened by anyone.');
        $this->line('To get a copy through the app, sign in as the owner, open Settings > Backups and choose "Download a copy of the key file". It asks for your password.');

        return self::SUCCESS;
    }
}
