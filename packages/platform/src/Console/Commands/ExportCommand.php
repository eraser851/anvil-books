<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\InstallState;
use Anvil\Platform\Transfer\Exporter;
use Anvil\Platform\Transfer\TransferException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Number;

/**
 * Makes an export: one ZIP file with all the data of this install, which
 * another install of the same version can import.
 *
 *   php artisan anvil:export                     a new file in exports/ in the data folder
 *   php artisan anvil:export --output=path.zip   the file you name (it must not exist yet)
 *
 * The file holds the account password hashes and all of the business data, so
 * it should be kept like a backup. It is never written inside public/. See
 * Anvil\Transfer\Exporter and docs/backup-restore.md.
 */
#[Signature('anvil:export {--output= : The ZIP file to write. It must not exist yet. By default a new file in the exports folder of the data folder}')]
#[Description('Export all the data of this install to one ZIP file that another install of the same version can import')]
class ExportCommand extends Command
{
    public function handle(Exporter $exporter, InstallState $state): int
    {
        // An export of an install that is not set up would import as an install
        // with no account to sign in with.
        if (! $state->isInstalled()) {
            $this->components->error('Setup has not finished, so there is nothing to export yet.');

            return self::FAILURE;
        }

        $output = $this->option('output');
        $destination = is_string($output) && $output !== ''
            ? $output
            : $exporter->folder().DIRECTORY_SEPARATOR.Exporter::fileName();

        try {
            $summary = $exporter->export($destination);
        } catch (TransferException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Exported %d %s from %d %s (%s).',
            $summary->rows(),
            $summary->rows() === 1 ? 'row' : 'rows',
            count($summary->tables),
            count($summary->tables) === 1 ? 'table' : 'tables',
            Number::fileSize($summary->bytes)
        ));

        foreach ($summary->tables as $table => $rows) {
            $this->components->twoColumnDetail($table, (string) $rows);
        }

        // The stored files, per store, each checked against its checksum (none in an install that registers no store).
        foreach ($summary->storedFiles as $store => $count) {
            $this->components->twoColumnDetail('Stored files: '.$store, (string) $count);
        }

        $this->line('The file is '.$summary->path);
        $this->newLine();
        $this->components->warn('This file holds the password hashes of the accounts and all of your business data. Keep it like a backup: private, and not in a shared or public place.');

        return self::SUCCESS;
    }
}
