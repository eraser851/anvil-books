<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\InstallState;
use Anvil\Platform\SetupCode;
use Anvil\Platform\StorageException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Shows the setup code that the setup wizard asks for, making one if there is
 * none yet. Once setup has finished there is no code, and this says so.
 *
 *   php artisan anvil:setup-code          a sentence and the code
 *   php artisan anvil:setup-code --raw    the code alone (for the desktop app)
 *
 * See Anvil\Platform\SetupCode.
 */
#[Signature('anvil:setup-code {--raw : Print the code alone, with nothing around it}')]
#[Description('Show the setup code for the first-run setup wizard')]
class SetupCodeCommand extends Command
{
    public function handle(SetupCode $code, InstallState $state): int
    {
        if ($state->isInstalled()) {
            if (! $this->option('raw')) {
                $this->components->info('Setup has finished, so there is no setup code. Sign in instead.');
            }

            return self::SUCCESS;
        }

        try {
            $current = $code->current();
        } catch (StorageException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('raw')) {
            $this->line($current);

            return self::SUCCESS;
        }

        $this->components->info('Enter this code on the first page of setup (/install):');
        $this->line('  '.$current);
        $this->newLine();
        $this->line('It is kept in '.$code->path().' until setup finishes.');

        return self::SUCCESS;
    }
}
