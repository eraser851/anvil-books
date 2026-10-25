<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdateService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Says what the latest update did, and whether one is prepared.
 *
 *   php artisan anvil:update:status
 *   php artisan anvil:update:status --ready
 *
 * With --ready it checks that a prepared update can be put in place now (it is
 * for this version and this program folder, and the unpacked new version is
 * still whole), and exits 0 if so and 1 with the reason if not. The launchers'
 * update helper asks this before it stops anything.
 */
#[Signature('anvil:update:status {--ready : Exit 0 only when a prepared update can be put in place now}')]
#[Description('Show the latest update and whether one is prepared')]
class UpdateStatusCommand extends Command
{
    public function handle(UpdateService $updates): int
    {
        if ($this->option('ready')) {
            try {
                $record = $updates->ready();
            } catch (UpdateException $exception) {
                $this->components->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->components->info(sprintf('Version %s is prepared and can replace version %s.', $record['to'], $record['from']));

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('This version', $updates->currentVersion()?->text ?? 'unknown');
        $this->components->twoColumnDetail('Program folder', $updates->configuredInstallDir() ?? 'not the desktop app');

        $unavailable = $updates->unavailableReason();

        if ($unavailable !== null) {
            $this->components->warn($unavailable);
        }

        $record = $updates->status();

        if ($record === null) {
            $this->components->info('No update has been prepared or installed here.');

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('Latest update', $record['from'].' to '.$record['to'].' ('.$record['state'].')');

        foreach (['prepared_at' => 'Prepared', 'backed_up_at' => 'Backed up', 'finished_at' => 'Finished', 'backup_file' => 'Backup before it', 'previous_dir' => 'Old program folder'] as $field => $label) {
            if ($record[$field] !== null) {
                $this->components->twoColumnDetail($label, (string) $record[$field]);
            }
        }

        if ($record['message'] !== null) {
            $this->newLine();
            $this->line((string) $record['message']);
        }

        return self::SUCCESS;
    }
}
