<?php

namespace Anvil\Platform\Install;

use Anvil\Platform\Backup\BackupException;
use Anvil\Platform\Backup\BackupSecret;
use Anvil\Platform\Backup\BackupService;
use Anvil\Platform\Backup\RestoreResult;
use Anvil\Platform\StorageException;
use Anvil\Platform\Transfer\TransferException;

/**
 * The setup wizard's way to bring books back from an encrypted backup, instead
 * of making an owner, a business and a chart of accounts. It is what the
 * restore page at /install/restore runs; ImportInstall does the same for an
 * export, and FinishInstall is the usual way.
 *
 * It is the same restore as "php artisan anvil:backup:restore" (see
 * Anvil\Platform\Backup\BackupService::restore), with every one of its checks and
 * refusals: the same product and version, a key that opens the backup, every
 * checksum, a database with the same layout and no data. The one difference is
 * where it restores to: the database chosen in the wizard's database step (or
 * the one the environment names), which is got ready exactly as when setup
 * finishes (see SetupDatabase), but only after the backup has been opened and
 * checked completely. A backup that is refused for anything wrong with the
 * backup or the key therefore has not touched the database at all; one that is
 * refused for what is in the database (a layout that differs, or data already
 * there) leaves an empty database with its tables made, as an import does, and
 * setup can go on the usual way.
 *
 * The accounts come with the backup, password hashes included, so there is no
 * owner to make; the person signs in with an account from the install the
 * backup came from.
 */
final class RestoreInstall
{
    public function __construct(
        private readonly SetupDatabase $database,
        private readonly BackupService $backups,
    ) {}

    /**
     * @param  string  $backupPath  the backup file, already on this server
     *
     * @throws InstallException the database step is not done, or the database cannot be got ready
     * @throws BackupException the backup cannot be opened or restored
     * @throws TransferException the backup's contents cannot be imported
     * @throws StorageException a file in the data folder could not be written
     */
    public function __invoke(Wizard $wizard, string $backupPath, BackupSecret $secret): RestoreResult
    {
        $database = $wizard->data('database');

        if ($database === null) {
            throw new InstallException('Choose where your data is kept first, then restore.');
        }

        $chosen = Wizard::databaseIsChosenByEnvironment() ? null : FinishInstall::databaseSettings($database);

        return $this->backups->restore($backupPath, $secret, fn (): array => [$chosen, $this->database->prepare($chosen)]);
    }
}
