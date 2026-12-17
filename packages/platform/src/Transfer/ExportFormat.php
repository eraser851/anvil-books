<?php

namespace Anvil\Platform\Transfer;

use Anvil\Platform\Files\FileStore;
use Anvil\Platform\Files\FileStores;
use ZipArchive;

/**
 * What an export is, in one place: its name and version, the names of the
 * files inside the ZIP, the limits an import holds a ZIP to, and the tables
 * that never travel. The layout is described for people in
 * docs/backup-restore.md, and a change to that layout changes VERSION.
 *
 * Inside the ZIP:
 *
 *     manifest.json            what this export is, and a SHA-256 of every file below
 *     tables/<table>.jsonl     the rows of one table, one JSON object per line
 *     data/settings.json       the install's settings, without the database section
 *     data/branding.json       the accent color (only when one is set)
 *     data/branding/logo.png   the logo (only when one is uploaded)
 *     files/<store>/<sha256>   a stored file of a store the product registers
 *                              (see Anvil\Platform\Files\FileStores), named by its
 *                              own SHA-256 (version 2 and later)
 *     data/secrets.json        the application's own secrets, only in the archive
 *                              sealed inside a backup, and only when there are any
 *                              (version 3; see Anvil\Platform\Backup\SealedSecrets)
 *
 * Version 2 added the stored files. An import reads version 1 and version 2;
 * a version 1 export never holds a stored file.
 *
 * Version 3 is the archive inside a backup that carries secrets, and nothing
 * else: an export is never written in it, an archive without secrets is still
 * written as version 2, and a version 3 archive always holds data/secrets.json.
 * Only a restore reads it (ExportArchive::open() with secrets allowed); an
 * import refuses it as a version it does not read. An older version of the
 * application refuses it the same way, rather than restoring the backup
 * without its secrets.
 *
 * Nothing in the ZIP is ever unpacked to a path the ZIP names. An import reads
 * the entries it knows by name and writes them to places of its own choosing.
 */
final class ExportFormat
{
    /** Written in every manifest as "format". */
    public const NAME = 'anvil-export';

    /** The layout version an export is written in. */
    public const VERSION = 2;

    /** The layout versions an import reads. Every other is refused. (A restore also reads SECRETS_VERSION; see above.) */
    public const READABLE_VERSIONS = [1, 2];

    /** The first layout version that may hold stored files. */
    public const STORED_FILES_SINCE = 2;

    /** The layout version of an archive that carries secrets: always and only such an archive. */
    public const SECRETS_VERSION = 3;

    /** The application's own secrets, in the archive sealed inside a backup (see Anvil\Platform\Backup\SealedSecrets). */
    public const SECRETS = 'data/secrets.json';

    public const MANIFEST = 'manifest.json';

    public const SETTINGS = 'data/settings.json';

    public const BRANDING = 'data/branding.json';

    public const LOGO = 'data/branding/logo.png';

    /** The folder inside the ZIP that holds the stored files, a folder per store. */
    public const STORED_FOLDER = 'files';

    /** The folder inside the data folder where exports are made and kept. */
    public const FOLDER = 'exports';

    /**
     * Temporary files of an export in progress start with this, so a leftover
     * can be told from a finished export and swept away later.
     */
    public const TEMPORARY_PREFIX = '.anvil-export-';

    /**
     * Tables that are never exported, and why. They hold the state of one
     * running install, not the business data, and moving them would do harm or
     * nothing. A table the migrations add later is exported unless it is
     * listed here. TableCatalog also leaves out Laravel's migrations log and
     * the schema fingerprint table; see TableCatalog::exclusions().
     */
    public const EXCLUDED_TABLES = [
        'sessions' => 'A browser session belongs to one browser on one server. Moved, it would only sign people out of a place they are no longer using.',
        'cache' => 'A cache holds copies that the application rebuilds by itself, and moved copies could be out of date.',
        'cache_locks' => 'Locks protect work that is running right now on one server.',
        'jobs' => 'Queued work belongs to the install that queued it. Moved, the same job could run twice.',
        'job_batches' => 'Batches of queued work belong to the install that queued it.',
        'failed_jobs' => 'Failed work belongs to the install that tried it.',
        'password_reset_tokens' => 'A reset link is a short-lived secret for one site, so it stays behind.',
    ];

    /**
     * The manifest is a list of tables and files, and the checksums of the
     * stored files (about 70 bytes each). A bigger one is not ours.
     */
    public const MAX_MANIFEST_BYTES = 16777216;

    /** The settings file is a few short fields. A bigger one is not ours. */
    public const MAX_SETTINGS_BYTES = 65536;

    /** The accent file is one short field (the same limit Branding reads with). */
    public const MAX_BRANDING_BYTES = 4096;

    /** A stored logo is a PNG of at most 1024 pixels a side (the same limit Branding reads with). */
    public const MAX_LOGO_BYTES = 8388608;

    /**
     * An export holds one entry per table and a few more, besides its stored
     * files. A ZIP with more is not ours.
     */
    public const MAX_ENTRIES = 2000;

    /** An export holds at most this many stored files, of all its stores together. */
    public const MAX_STORED_FILES = 100000;

    /**
     * No file of an export, unpacked, is bigger than this (8 GiB). A ZIP can be
     * made to unpack into far more than it is, so an import stops reading a file
     * at the size the ZIP itself declares and refuses a declared size above this.
     */
    public const MAX_FILE_BYTES = 8589934592;

    /** Whether PHP can read and write ZIP files here (the zip extension). */
    public static function isAvailable(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /**
     * @throws TransferException when PHP has no zip support
     */
    public static function requireZipSupport(): void
    {
        if (! self::isAvailable()) {
            throw new TransferException('PHP on this server has no zip support (the zip extension), so exports cannot be made or read here.');
        }
    }

    /** The place of a table's rows inside the ZIP. */
    public static function tableFile(string $table): string
    {
        return 'tables/'.$table.'.jsonl';
    }

    /**
     * Whether a table name can be written into a ZIP entry name as it is: letters,
     * digits and underscores, from 1 to 64 characters. Laravel's own table names
     * all are. An import also checks every table name in a manifest this way
     * before it uses it.
     */
    public static function isTableName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9_]{1,64}$/D', $name) === 1;
    }

    /** The place of a stored file inside the ZIP. */
    public static function storedFile(string $store, string $hash): string
    {
        return self::STORED_FOLDER.'/'.$store.'/'.$hash;
    }

    /**
     * The store and the checksum a stored file's entry name holds, or null when
     * the name is not that of a stored file.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function parseStoredFile(string $path): ?array
    {
        if (preg_match('~^'.self::STORED_FOLDER.'/([a-z][a-z0-9_]{0,31})/([0-9a-f]{64})$~D', $path, $match) !== 1
            || ! FileStores::isName($match[1])
            || ! FileStore::isHash($match[2])) {
            return null;
        }

        return [$match[1], $match[2]];
    }

    /** Whether this is the name of an entry an export may hold, apart from the manifest and the stored files. */
    public static function isKnownFile(string $path): bool
    {
        if (in_array($path, [self::SETTINGS, self::BRANDING, self::LOGO, self::SECRETS], true)) {
            return true;
        }

        return preg_match('~^tables/([A-Za-z0-9_]{1,64})\.jsonl$~D', $path) === 1;
    }
}
