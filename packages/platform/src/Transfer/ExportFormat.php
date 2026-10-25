<?php

namespace Anvil\Platform\Transfer;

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
 *
 * Nothing in the ZIP is ever unpacked to a path the ZIP names. An import reads
 * the entries it knows by name and writes them to places of its own choosing.
 */
final class ExportFormat
{
    /** Written in every manifest as "format". */
    public const NAME = 'anvil-export';

    /** The layout version. An import reads this version and refuses every other. */
    public const VERSION = 1;

    public const MANIFEST = 'manifest.json';

    public const SETTINGS = 'data/settings.json';

    public const BRANDING = 'data/branding.json';

    public const LOGO = 'data/branding/logo.png';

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

    /** The manifest is a list of tables and files. A bigger one is not ours. */
    public const MAX_MANIFEST_BYTES = 4194304;

    /** The settings file is a few short fields. A bigger one is not ours. */
    public const MAX_SETTINGS_BYTES = 65536;

    /** The accent file is one short field (the same limit Branding reads with). */
    public const MAX_BRANDING_BYTES = 4096;

    /** A stored logo is a PNG of at most 1024 pixels a side (the same limit Branding reads with). */
    public const MAX_LOGO_BYTES = 8388608;

    /** An export holds one entry per table and a few more. A ZIP with more is not ours. */
    public const MAX_ENTRIES = 2000;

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

    /** Whether this is the name of an entry an export may hold, apart from the manifest. */
    public static function isKnownFile(string $path): bool
    {
        if (in_array($path, [self::SETTINGS, self::BRANDING, self::LOGO], true)) {
            return true;
        }

        return preg_match('~^tables/([A-Za-z0-9_]{1,64})\.jsonl$~D', $path) === 1;
    }
}
