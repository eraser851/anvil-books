<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\Backup\BackupFormat;
use Anvil\Platform\Update\UpdateException;
use Anvil\Platform\Update\UpdateService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Checks an update package and prepares it: the first half of installing an
 * update.
 *
 *   php artisan anvil:update path/to/anvil-books-0.3.1-windows-x86_64.zip
 *   php artisan anvil:update path/to/package.zip --check
 *
 * With --check it only says whether the package is genuine (signed by a trusted
 * key, every file as the signed list says), for this computer and newer than this
 * install, and changes nothing. Without it, it also checks the install (its
 * version, the program folder, a usable backup key) and unpacks the new version
 * beside the program folder, ready to be put in place.
 *
 * Putting it in place is the launcher's job, because the app has to be stopped
 * for it: on Windows "launcher.ps1 -Update FILE", on Linux "<runner> --update
 * FILE" run this command and then do the rest. See Anvil\Platform\Update\UpdateService and
 * docs/updates.md.
 */
#[Signature('anvil:update {package : The update package (a ZIP file)} {--check : Only check the package; change nothing} {--install-dir= : The program folder to update (the launchers set it)}')]
#[Description('Check an update package and unpack it beside the program folder, ready for the launcher to put in place')]
class UpdateCommand extends Command
{
    public function handle(UpdateService $updates): int
    {
        $package = (string) $this->argument('package');

        try {
            if ($this->option('check')) {
                $checked = $updates->check($package);
                $manifest = $checked['manifest'];

                $this->components->info(sprintf('The package is genuine and whole: version %s for %s %s, signed with key %s.', $manifest->version, $manifest->platform, $manifest->arch, $checked['key_id']));
                $this->components->twoColumnDetail('Files', number_format(count($manifest->files)).' ('.BackupFormat::size($manifest->totalBytes()).')');
                $this->components->twoColumnDetail('This install', $checked['from'] ?? 'version unknown');

                return self::SUCCESS;
            }

            $installDir = $this->option('install-dir');
            $record = $updates->prepare($package, is_string($installDir) && $installDir !== '' ? $installDir : null);
        } catch (UpdateException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf('Version %s is checked and unpacked, ready to replace version %s.', $record['to'], $record['from']));
        $this->components->twoColumnDetail('Signed with key', (string) $record['key_id']);
        $this->components->twoColumnDetail('Unpacked in', (string) $record['staging_dir']);
        $this->newLine();
        $this->line('Nothing has changed yet. The launcher puts it in place: it stops the app, makes a backup, swaps the program folders, starts the new version, and puts the old one back if the new one does not work.');

        return self::SUCCESS;
    }
}
