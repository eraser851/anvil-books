<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdateService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Throws a prepared update away: removes the unpacked new version beside the
 * program folder. Nothing else was changed by preparing it, so nothing else is
 * undone.
 *
 *   php artisan anvil:update:discard
 */
#[Signature('anvil:update:discard')]
#[Description('Throw away a prepared update (the unpacked new version)')]
class UpdateDiscardCommand extends Command
{
    public function handle(UpdateService $updates): int
    {
        try {
            $updates->discard();
        } catch (UpdateException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('The prepared update was discarded. Nothing else was changed.');

        return self::SUCCESS;
    }
}
