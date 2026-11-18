<?php

namespace Anvil\Platform\Console\Commands;

use Anvil\Platform\StorageException;
use Anvil\Platform\Transfer\Importer;
use Anvil\Platform\Transfer\TransferException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Imports an export made by another install of the same version.
 *
 *   php artisan anvil:import path/to/export.zip
 *
 * The database must already have its tables (setup makes them, or run
 * "php artisan migrate") and must hold no rows in any table the export
 * carries: an import never merges into data and never replaces it. A ZIP that
 * is damaged, from another product or version, or whose checksums do not
 * match is refused, and so is a database that is not the same version. A
 * refused import, or one that fails half-way, changes nothing.
 *
 * settings.json keeps this install's own database section. See
 * Anvil\Transfer\Importer and docs/backup-restore.md.
 */
#[Signature('anvil:import {file : The export ZIP file, made by anvil:export or by Settings > Export}')]
#[Description('Import an export into this install, whose database must be empty')]
class ImportCommand extends Command
{
    public function handle(Importer $importer): int
    {
        $file = (string) $this->argument('file');

        try {
            $summary = $importer->importFile($file, $importer->currentDatabaseSettings());
        } catch (TransferException|StorageException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Imported %d %s into %d %s.',
            $summary->rows(),
            $summary->rows() === 1 ? 'row' : 'rows',
            count($summary->tables),
            count($summary->tables) === 1 ? 'table' : 'tables'
        ));

        foreach ($summary->tables as $table => $rows) {
            $this->components->twoColumnDetail($table, (string) $rows);
        }

        // The stored files, per store, each checked against its checksum (none in an install that registers no store).
        foreach ($summary->storedFiles as $store => $count) {
            $this->components->twoColumnDetail('Stored files: '.$store, (string) $count);
        }

        // Anything that was left out (a logo this server could not check).
        foreach ($summary->notes as $note) {
            $this->components->warn($note);
        }

        $this->newLine();
        $this->line('Sign in with an account from the install the export came from.');

        return self::SUCCESS;
    }
}
