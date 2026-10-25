<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdateService;
use Anvil\Platform\Update\UpdateState;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Records how an update ended. The launchers' update helper runs it at the end,
 * with whichever version is in place by then (the new one when it worked, the old
 * one when it was put back):
 *
 *   php artisan anvil:update:finish installed
 *   php artisan anvil:update:finish rolled-back --reason=start-failed
 *
 * The outcome is one of installed, rolled-back, rollback-failed and not-installed;
 * the reason is a short code (UpdateService::REASONS) that becomes a plain
 * sentence on the Updates page. It prints the sentence.
 */
#[Signature('anvil:update:finish {outcome : installed, rolled-back, rollback-failed or not-installed} {--reason= : Why it did not work, as a code (start-failed, swap-failed, and the others the helper uses)}')]
#[Description('Record how an update ended (run by the update helper)')]
class UpdateFinishCommand extends Command
{
    public function handle(UpdateService $updates): int
    {
        $reason = $this->option('reason');

        try {
            $record = $updates->finish((string) $this->argument('outcome'), is_string($reason) && $reason !== '' ? $reason : null);
        } catch (UpdateException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $record['state'] === UpdateState::INSTALLED
            ? $this->components->info((string) $record['message'])
            : $this->components->warn((string) $record['message']);

        return self::SUCCESS;
    }
}
