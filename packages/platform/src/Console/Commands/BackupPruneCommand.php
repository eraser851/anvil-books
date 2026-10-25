<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\Retention;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Deletes old backups by the retention rules, or with --dry-run only says what
 * it would keep and delete.
 *
 *   php artisan anvil:backup:prune --dry-run
 *   php artisan anvil:backup:prune
 *
 * The rules keep the newest backup of each of the last N days, weeks and months
 * (ANVIL_BACKUP_KEEP_DAILY, _WEEKLY and _MONTHLY). The newest backup is never
 * deleted. Only files named like this product's backups are looked at.
 */
#[Signature('anvil:backup:prune {--dry-run : Only list what would be kept and deleted}')]
#[Description('Delete old backups by the retention rules (or list what would be deleted with --dry-run)')]
class BackupPruneCommand extends Command
{
    public function handle(BackupService $backups): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $retention = Retention::fromConfig();
        $result = $backups->prune($dryRun);

        $this->line(sprintf('Keeping the newest backup of each of the last %d days, %d weeks and %d months, and always the newest backup.', $retention->daily, $retention->weekly, $retention->monthly));
        $this->newLine();

        if ($result['plan'] === []) {
            $this->components->info('There are no backups in the backups folder.');

            return self::SUCCESS;
        }

        foreach ($result['plan'] as $entry) {
            $file = $entry['file'];
            $verdict = $entry['keep'] ? 'keep   ' : ($dryRun ? 'delete ' : (in_array($file->name, $result['deleted'], true) ? 'deleted' : 'FAILED '));

            $this->components->twoColumnDetail(
                $verdict.' '.$file->name,
                BackupFormat::size($file->bytes).($entry['keep'] ? ' ('.implode(', ', $entry['reasons']).')' : '')
            );
        }

        $delete = count(array_filter($result['plan'], static fn (array $entry): bool => ! $entry['keep']));

        $this->newLine();

        if ($dryRun) {
            $this->components->info($delete === 0 ? 'Nothing would be deleted.' : $delete.' '.($delete === 1 ? 'backup' : 'backups').' would be deleted. Nothing was changed.');

            return self::SUCCESS;
        }

        if ($result['failed'] !== []) {
            $this->components->error(count($result['failed']).' old '.(count($result['failed']) === 1 ? 'backup' : 'backups').' could not be deleted. Check that this site may write to the backups folder.');

            return self::FAILURE;
        }

        $this->components->info($delete === 0 ? 'Nothing to delete.' : 'Deleted '.count($result['deleted']).' old '.(count($result['deleted']) === 1 ? 'backup' : 'backups').'.');

        return self::SUCCESS;
    }
}
