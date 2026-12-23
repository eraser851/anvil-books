<?php

namespace Anvil\Platform\Files;

use LogicException;

/**
 * The stored-file stores a product registers, from config/anvil.php:
 *
 *     'transfer' => [
 *         'file_stores' => [
 *             'attachments' => ['max_bytes' => 10485760],
 *         ],
 *     ],
 *
 * Each store is a folder of the data folder with the store's name, its files
 * named by their SHA-256 (see FileStore). An export and a backup carry every
 * file of every store here, and an import or a restore refuses an archive that
 * carries files of a store this install does not register.
 *
 * A store's name is a lower-case word (a letter, then letters, digits and
 * underscores, at most 32), never one of the data folder's own folders. Its
 * "max_bytes" is the largest new file it takes, from 1 byte to 1 GiB. It
 * applies only when a file is stored for the first time: a file already in
 * the store always goes into a backup, and a backup or an export always puts
 * back the files it holds, so lowering the limit never refuses an older one.
 *
 * Books registers two: "documents", the PDFs of issued invoices and credit
 * notes, and "receipts", the files kept with expenses and transfers. The
 * platform's own tests register one that exists only in the tests.
 */
final class FileStores
{
    /** The largest "max_bytes" a store may have (1 GiB). */
    public const MAX_FILE_BYTES = 1073741824;

    /**
     * Folders and files of the data folder that the platform or Laravel use
     * already, so no store may have their name.
     */
    public const RESERVED = ['backups', 'branding', 'exports', 'files', 'framework', 'logs', 'private', 'public', 'scheduler', 'tables', 'tmp', 'update', 'data'];

    /** Whether a text can be the name of a store. */
    public static function isName(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $name) === 1 && ! in_array($name, self::RESERVED, true);
    }

    /**
     * Every registered store, by name, in name order.
     *
     * @return array<string, FileStore>
     *
     * @throws LogicException the configuration is wrong (a mistake in the product, not something a person can fix)
     */
    public static function all(): array
    {
        $configured = config('anvil.transfer.file_stores', []);

        if ($configured === null) {
            return [];
        }

        if (! is_array($configured)) {
            throw new LogicException('anvil.transfer.file_stores must be a list of stores by name.');
        }

        $stores = [];

        foreach ($configured as $name => $settings) {
            $name = (string) $name;

            if (! self::isName($name)) {
                throw new LogicException('A stored-file store has a name that cannot be used: '.$name.'.');
            }

            $max = is_array($settings) ? ($settings['max_bytes'] ?? null) : null;

            if (! is_int($max) || $max < 1 || $max > self::MAX_FILE_BYTES) {
                throw new LogicException('The stored-file store "'.$name.'" needs a max_bytes from 1 to '.self::MAX_FILE_BYTES.'.');
            }

            $stores[$name] = new FileStore($name, $max);
        }

        ksort($stores, SORT_STRING);

        return $stores;
    }

    /** One store by name, or null when the product registers none by that name. */
    public static function find(string $name): ?FileStore
    {
        return self::all()[$name] ?? null;
    }
}
