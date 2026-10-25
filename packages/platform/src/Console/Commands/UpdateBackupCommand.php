<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Update\UpdateBusyException;
use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdateService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The backup just before an update. The launchers' update helper runs it with
 * the old version, after it has stopped the scheduler and the server, so the
 * backup holds the books exactly as they are when the new version takes over:
 *
 *   php artisan anvil:update:backup --path-only
 *
 * It makes a backup only for a prepared update (see UpdateService::ready()). With
 * --path-only it prints nothing but the backup's path, for the helper to read.
 *
 * Exit codes: 0 made; 1 not made; 2 another backup or restore was running (the
 * helper says "try again in a minute" for that one).
 */
#[Signature('anvil:update:backup {--path-only : Print only the path of the backup}')]
#[Description('Make the backup before an update (run by the update helper while the app is stopped)')]
class UpdateBackupCommand extends Command
{
    public const BUSY = 2;

    public function handle(UpdateService $updates): int
    {
        try {
            $result = $updates->backup();
        } catch (UpdateBusyException $exception) {
            // The one refusal the helper treats differently: nothing is wrong, it is only early.
            $this->components->error($exception->getMessage());

            return self::BUSY;
        } catch (UpdateException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('path-only')) {
            $this->line($result->path);

            return self::SUCCESS;
        }

        $this->components->info(sprintf('The backup before the update is made and checked (%s).', BackupFormat::size($result->bytes)));
        $this->line('The file is '.$result->path);

        return self::SUCCESS;
    }
}
