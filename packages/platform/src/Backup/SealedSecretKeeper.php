<?php

namespace Anvil\Platform\Backup;

use Anvil\Platform\Transfer\FileChanges;
use Anvil\Platform\Transfer\TransferException;
use Illuminate\Database\Connection;

/**
 * What an application implements to carry one secret of its own inside its
 * backups (see SealedSecrets): a key it keeps in the data folder wrapped under
 * something a backup does not carry, for example.
 *
 * The secret travels only inside a backup's own encryption. It is never in an
 * export. It is registered by name in config/anvil.php:
 *
 *     'backup_secrets' => [
 *         'vault_key' => App\Vault\VaultKeyKeeper::class,
 *     ],
 *
 * The class is made by the container, so it may ask for what it needs in its
 * constructor.
 */
interface SealedSecretKeeper
{
    /**
     * The bytes to seal into the backup being made now, or null when there is
     * nothing to carry yet. From 1 to SealedSecrets::MAX_SECRET_BYTES bytes.
     * Called once for every backup, while the backup holds its lock, before
     * the rows are read. An exception stops the backup, which is then recorded
     * as failed.
     */
    public function secretForBackup(): ?string;

    /**
     * Take the secret back during a restore.
     *
     * Called only after the backup has been opened with its key, every block
     * authenticated, every checksum of the archive and the secrets entry
     * checked, and only when the restore goes ahead: inside the import's
     * database transaction, after every row and every stored file is in place
     * and before the install is marked as installed. $secret is null when the
     * backup carried none under this keeper's name (a backup made before the
     * application kept one).
     *
     * Use $database, never the default connection: the setup wizard's restore
     * imports into a connection of its own. Note every file you write in $files
     * first (FileChanges::write(), or remember() before writing it yourself), so
     * that a failure puts it back. Throwing undoes the whole restore: no row,
     * no file and no secret stays. Throw a TransferException to have its message
     * shown to the person as it is; any other exception is shown as "the import
     * failed and was undone" and only its kind is logged.
     *
     * @throws TransferException
     */
    public function restoreSecret(#[\SensitiveParameter] ?string $secret, Connection $database, FileChanges $files): void;
}
