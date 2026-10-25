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
 * Makes the daily backup that was missed, when one is missing: a computer that
 * is switched off at the daily time makes no backup then, and this makes it up
 * when the computer is on again.
 *
 *   php artisan anvil:backup:catch-up
 *
 * It makes a backup only when today's backup time has passed and there is no
 * backup from the last 24 hours (ANVIL_BACKUP_CATCH_UP_HOURS), and tries at most
 * once for each day, so it can be run as often as you like: the scheduler runs
 * it every hour, and the desktop app runs it each time it starts. It never runs
 * beside another backup or restore (it ends quietly instead). The run is
 * recorded as a "catch-up". --check only says whether a backup is due, and why.
 *
 * See Anvil\Platform\Backup\CatchUp for the rules and docs/backup-restore.md.
 */
#[Signature('anvil:backup:catch-up {--scheduled : Run as the scheduler or the desktop app does: print nothing when nothing is due} {--check : Say whether a backup is due and why, and make nothing}')]
#[Description('Make the daily backup now if it was missed (the computer was off at the daily time)')]
class BackupCatchUpCommand extends Command
{
    public function handle(BackupService $backups, InstallState $state): int
    {
        $scheduled = (bool) $this->option('scheduled');

        if (! $state->isInstalled()) {
            if (! $scheduled) {
                $this->components->info('Setup has not finished, so there is nothing to back up yet.');
            }

            return self::SUCCESS;
        }

        try {
            $result = $backups->catchUp((bool) $this->option('check'));
        } catch (BackupBusyException $exception) {
            // Another backup is running, which is as good as having made this one.
            if (! $scheduled) {
                $this->components->info($exception->getMessage());
            }

            return self::SUCCESS;
        } catch (BackupException|TransferException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('check')) {
            $this->components->info($result->decision->due() ? 'A catch-up backup is due.' : 'Nothing to catch up.');
            $this->line($result->decision->message);

            return self::SUCCESS;
        }

        $made = $result->backup;

        if ($made === null) {
            if (! $scheduled) {
                $this->components->info('Nothing to catch up. '.$result->decision->message);
            }

            return self::SUCCESS;
        }

        $this->components->info(sprintf(
            'Catch-up backup made%s (%s).',
            $made->verified ? ' and checked' : ', but not checked (the check is switched off)',
            BackupFormat::size($made->bytes)
        ));
        $this->components->twoColumnDetail('File', $made->name);
        $this->components->twoColumnDetail('Rows', $made->rows().' in '.count($made->tables).' '.(count($made->tables) === 1 ? 'table' : 'tables'));
        $this->line($result->decision->message);

        if ($made->deleted !== []) {
            $this->components->twoColumnDetail('Old backups deleted', (string) count($made->deleted));
        }

        if ($made->pruneProblem !== null) {
            $this->components->warn($made->pruneProblem);
        }

        return self::SUCCESS;
    }
}
