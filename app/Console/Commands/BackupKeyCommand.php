<?php

namespace App\Console\Commands;

use App\Backup\BackupException;
use App\Backup\BackupKeyFile;
use App\Backup\KeySource;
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
 * be opened only with its key.
 */
#[Signature('anvil:backup:key')]
#[Description('Make the backup key file in the data folder, if no backup key is set')]
class BackupKeyCommand extends Command
{
    public function handle(KeySource $keys): int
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

        $this->components->info('Made a backup key file.');
        $this->line('The file is '.$status['defaultPath']);
        $this->newLine();
        $this->components->warn('Keep a copy of this file somewhere other than this computer, for example in a password manager (it is a short text file). A backup can be opened only with this key. If the computer is lost and so is the key, the backups cannot be opened by anyone.');

        return self::SUCCESS;
    }
}
