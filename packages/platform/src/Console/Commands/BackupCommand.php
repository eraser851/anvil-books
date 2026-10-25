<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\Backup\BackupBusyException;
use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\InstallState;
use Anvil\Platform\Transfer\TransferException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Makes an encrypted backup now: an export of everything in this install,
 * sealed with the backup key, checked, and put in the backups folder (backups/
 * in the data folder, or ANVIL_BACKUP_DIR). The scheduler runs it daily with
 * --scheduled. Old backups are deleted by the retention rules afterwards, unless
 * --no-prune is given.
 *
 *   php artisan anvil:backup
 *
 * See Anvil\Platform\Backup\BackupService and docs/backup-restore.md.
 */
#[Signature('anvil:backup {--scheduled : Run as the scheduler does: quiet and successful when setup has not finished yet} {--no-prune : Do not delete old backups afterwards}')]
#[Description('Make an encrypted backup of this install now')]
class BackupCommand extends Command
{
    public function handle(BackupService $backups, InstallState $state): int
    {
        $scheduled = (bool) $this->option('scheduled');

        if ($scheduled && ! $state->isInstalled()) {
            $this->components->info('Setup has not finished, so there is nothing to back up yet.');

            return self::SUCCESS;
        }

        try {
            $result = $backups->backup($scheduled ? 'scheduled' : 'command', ! $this->option('no-prune'));
        } catch (BackupBusyException $exception) {
            // A scheduled run that finds another backup running has nothing to add, and is not a failure.
            if ($scheduled) {
                $this->components->info($exception->getMessage());

                return self::SUCCESS;
            }

            $this->components->error($exception->getMessage());

            return self::FAILURE;
        } catch (BackupException|TransferException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Backup made%s (%s).',
            $result->verified ? ' and checked' : ', but not checked (the check is switched off)',
            BackupFormat::size($result->bytes)
        ));
        $this->components->twoColumnDetail('File', $result->name);
        $this->components->twoColumnDetail('Rows', $result->rows().' in '.count($result->tables).' '.(count($result->tables) === 1 ? 'table' : 'tables'));
        $this->components->twoColumnDetail('Sealed with', $result->header->keyType === 'passphrase' ? 'a passphrase' : 'a key file');
        $this->line('The file is '.$result->path);

        if ($result->deleted !== []) {
            $this->components->twoColumnDetail('Old backups deleted', (string) count($result->deleted));
        }

        if ($result->pruneProblem !== null) {
            $this->components->warn($result->pruneProblem);
        }

        $this->newLine();
        $this->components->warn('A backup can be opened only with its key. Keep a copy of the key somewhere other than this computer, and copy the backup somewhere else too.');

        return self::SUCCESS;
    }
}
