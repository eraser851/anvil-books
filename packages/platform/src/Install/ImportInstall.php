<?php

namespace Anvil\Platform\Install;

use Anvil\Platform\StorageException;
use Anvil\Platform\Transfer\ExportArchive;
use Anvil\Platform\Transfer\Importer;
use Anvil\Platform\Transfer\ImportSummary;
use Anvil\Platform\Transfer\TransferException;

/**
 * The setup wizard's other way to finish: instead of making an owner, a
 * business and a chart of accounts, it brings in an export made by another
 * install of the same version. It is what the import page at /install/import
 * runs; FinishInstall is the usual way.
 *
 * In this order:
 *
 *  1. the ZIP is opened and checked (see ExportArchive). A damaged file, a
 *     file from another product, an unknown format version or a checksum that
 *     does not match is refused here, before the database is touched;
 *  2. the database is got ready exactly as FinishInstall gets it ready (see
 *     SetupDatabase): the one the environment names, or the one chosen in the
 *     wizard, with its tables made by the migrations;
 *  3. the Importer does the rest (see Importer). The database section of
 *     settings.json is the one chosen in the wizard, as when setup finishes
 *     the usual way. The export's own settings never carry one.
 *
 * The accounts come with the export, password hashes included, so there is no
 * owner to make; the person signs in with an account from the old install.
 * Importing refuses a database that already has data, so it can no more add a
 * second owner than FinishInstall can.
 */
final class ImportInstall
{
    public function __construct(
        private readonly SetupDatabase $database,
        private readonly Importer $importer,
    ) {}

    /**
     * @throws InstallException the database step is not done, or the database cannot be got ready
     * @throws TransferException the export cannot be imported
     * @throws StorageException a file in the data folder could not be written
     */
    public function __invoke(Wizard $wizard, string $zipPath): ImportSummary
    {
        $database = $wizard->data('database');

        if ($database === null) {
            throw new InstallException('Choose where your data is kept first, then import.');
        }

        $archive = ExportArchive::open($zipPath);

        try {
            $chosen = Wizard::databaseIsChosenByEnvironment() ? null : FinishInstall::databaseSettings($database);

            $connection = $this->database->prepare($chosen);

            return $this->importer->import($archive, $chosen, $connection);
        } finally {
            $archive->close();
        }
    }
}
