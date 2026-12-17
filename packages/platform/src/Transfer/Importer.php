<?php

namespace Anvil\Platform\Transfer;

use Anvil\Core\SchemaFingerprint;
use Anvil\Platform\Branding;
use Anvil\Platform\Files\FileStore;
use Anvil\Platform\Files\FileStores;
use Anvil\Platform\InstallState;
use Anvil\Platform\InvalidLogoException;
use Anvil\Platform\LogoImage;
use Anvil\Platform\SettingsStore;
use Anvil\Platform\SetupCode;
use Anvil\Platform\StorageException;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * Brings an export into an empty install of the same version.
 *
 * Nothing is changed until every check has passed. Opening the ZIP
 * ({@see ExportArchive::open()}) has already refused a damaged file, an
 * unknown format version, another product and any file whose SHA-256 differs
 * from the manifest. This class then refuses, in this order:
 *
 *  1. a database that is not the same version: its schema fingerprint, the
 *     migrations that have run, its tables or their columns differ from the
 *     export's ("export and import between the same version");
 *  2. a database that already holds rows in any table the export carries;
 *  3. settings, accent or logo files that this version would not have written;
 *  4. stored files of a store this install does not register (see
 *     FileStores), or whose place in the data folder holds a different,
 *     damaged file already. A store's size limit is not applied: it is for
 *     new files, and a file in a backup was stored under the limit of its day.
 *
 * The logo is never stored as it arrives: it is drawn again as a new PNG, as
 * an uploaded logo is (see checkedLogo()).
 *
 * Then, as one unit that is undone if any part fails:
 *
 *  - the rows of every table are inserted in foreign-key order (TableCatalog),
 *    inside one database transaction. A table that points at itself is filled
 *    parent rows first;
 *  - the data-folder files are written one at a time, each in one step
 *    (AtomicFile): settings.json with the database section of THIS install
 *    (an export never carries one), branding.json, and the logo;
 *  - the stored files are put back in their stores, each read from the ZIP
 *    again and checked against its SHA-256 as it is written (FileStore), so a
 *    file that does not match is refused and undoes the whole import. A file
 *    the store holds already, unchanged, is left as it is;
 *  - the install is marked as installed (InstallState), unless it already is.
 *
 * If anything fails, the transaction is rolled back and every file written is
 * put back as it was (FileChanges), so nothing is half-imported. Only after the
 * transaction has committed is the setup code deleted.
 *
 * Files the export does not have are left alone: an import adds what it
 * brings and removes nothing it did not write.
 */
final class Importer
{
    public function __construct(
        private readonly SettingsStore $settings,
        private readonly Branding $branding,
        private readonly InstallState $state,
        private readonly SetupCode $code,
    ) {}

    /**
     * Open an export ZIP, import it, and let go of the file.
     *
     * @param  array<string, string|int>|null  $ownDatabase  the database section settings.json is to have after the import (see import())
     * @param  string|null  $connection  the database connection to import into, or null for the default one
     *
     * @throws TransferException
     */
    public function importFile(string $path, ?array $ownDatabase, ?string $connection = null): ImportSummary
    {
        $archive = ExportArchive::open($path);

        try {
            return $this->import($archive, $ownDatabase, $connection);
        } finally {
            $archive->close();
        }
    }

    /**
     * The database section this install's own settings.json has now, which an
     * import keeps. A settings file that is there but cannot be read stops the
     * import: it may hold the only copy of the database password, and the
     * import would write over it.
     *
     * @return array<string, string|int>|null
     *
     * @throws TransferException
     */
    public function currentDatabaseSettings(): ?array
    {
        if ($this->settings->exists() && $this->settings->read() === []) {
            throw new TransferException('The settings file in the data folder cannot be read, so nothing was imported. It may hold the database password. Fix or remove it, then import again.');
        }

        return $this->settings->database();
    }

    /**
     * Import an opened export.
     *
     * @param  array<string, string|int>|null  $ownDatabase  the database section for the new settings.json: what this install uses to reach its database (setup passes the answer from its database step; the command passes what settings.json holds now), or null when the environment names the database and settings.json has none
     * @param  string|null  $connection  the database connection to import into, or null for the default one
     * @param  (Closure(Connection, FileChanges): void)|null  $beforeCommit  called inside the transaction once every row, data file and stored file is in place, and before the install is marked as installed; a restore hands the backup's secrets to the application here (see BackupService). Anything it throws undoes the whole import, and a file it notes in the FileChanges is put back too.
     *
     * @throws TransferException
     */
    public function import(ExportArchive $archive, ?array $ownDatabase, ?string $connection = null, ?Closure $beforeCommit = null): ImportSummary
    {
        $manifest = $archive->manifest();
        $database = DB::connection($connection);

        // Checks first: nothing below changes anything until they have all passed.
        try {
            $catalog = TableCatalog::read($database);

            if ($catalog->tables() === []) {
                throw new TransferException('This database has no tables yet, so there is nothing to import into. Create the tables first (setup does this; otherwise run "php artisan migrate").');
            }

            $this->requireSameVersion($manifest, $database, $catalog);
            $this->requireEmptyDatabase($database, $catalog);
        } catch (QueryException $exception) {
            throw $this->databaseProblem($exception);
        }

        $settings = $this->settingsToWrite($archive, $ownDatabase);
        $accent = $this->accentToWrite($archive);
        $notes = [];
        $logo = $this->logoToWrite($archive, $notes);
        $stores = $this->storesToWrite($archive);

        // The changes: a database transaction and the files, undone together.
        $changes = new FileChanges;
        $tables = [];
        $files = [];
        $marked = false;

        try {
            $database->transaction(function () use ($archive, $catalog, $database, $changes, $settings, $accent, $logo, $stores, $beforeCommit, &$tables, &$files, &$marked): void {
                foreach ($catalog->tables() as $table) {
                    $tables[$table->name] = $this->insertTable($database, $table, $archive);
                }

                if ($settings !== []) {
                    $changes->remember($this->settings->path());
                    $this->settings->write($settings);
                    $files[] = ExportFormat::SETTINGS;
                }

                if ($accent !== null) {
                    $changes->write($this->branding->path(), $accent);
                    $files[] = ExportFormat::BRANDING;
                }

                if ($logo !== null) {
                    $changes->write($this->branding->logoPath(), $logo);
                    $files[] = ExportFormat::LOGO;
                }

                $this->writeStoredFiles($archive, $stores, $changes);

                if ($beforeCommit !== null) {
                    $beforeCommit($database, $changes);
                }

                if (! $this->state->isInstalled()) {
                    $changes->remember($this->state->path());
                    $this->state->markInstalled();
                    $marked = true;
                }
            });
        } catch (Throwable $exception) {
            $changes->rollBack();

            throw $this->explain($exception);
        }

        // Committed. The setup code has done its job once the install is set up.
        if ($marked) {
            $this->code->forget();
        }

        return new ImportSummary($tables, $files, $manifest->appVersion, $manifest->createdAt, $manifest->databaseDriver, $notes, $manifest->storedCounts());
    }

    /**
     * @throws TransferException
     */
    private function requireSameVersion(Manifest $manifest, Connection $database, TableCatalog $catalog): void
    {
        $same = hash_equals($manifest->schemaFingerprint, SchemaFingerprint::compute($database))
            && $manifest->migrations === TableCatalog::migrationLog($database)
            && $this->sameTables($manifest, $catalog);

        if ($same) {
            return;
        }

        $version = Manifest::label($manifest->appVersion);

        throw new TransferException(sprintf(
            'This export was made by a different version of %s%s: the layout of its database does not match the layout of this one. Nothing was imported. Export and import between the same version.',
            config('anvil.name'),
            $version === null ? '' : ' (version '.$version.')'
        ));
    }

    /** Whether the export has the same tables, with the same columns, as this database. */
    private function sameTables(Manifest $manifest, TableCatalog $catalog): bool
    {
        $given = $manifest->tableNames();
        $own = $catalog->names();

        sort($given, SORT_STRING);
        sort($own, SORT_STRING);

        if ($given !== $own) {
            return false;
        }

        foreach ($catalog->tables() as $table) {
            $entry = $manifest->table($table->name);

            if ($entry === null
                || self::sorted($entry['columns']) !== self::sorted($table->columns)
                || self::sorted($entry['binary_columns']) !== self::sorted($table->binaryColumns)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * @throws TransferException
     */
    private function requireEmptyDatabase(Connection $database, TableCatalog $catalog): void
    {
        foreach ($catalog->tables() as $table) {
            if ($database->table($table->name)->exists()) {
                throw new TransferException('The database already holds data (in the table "'.$table->name.'"), so nothing was imported. An export can only be imported into an empty database.');
            }
        }
    }

    /**
     * The new settings.json: this install's own database section, and the
     * business and chart-of-accounts answers from the export. Empty when there
     * is nothing to write.
     *
     * @param  array<string, string|int>|null  $ownDatabase
     * @return array<string, mixed>
     *
     * @throws TransferException
     */
    private function settingsToWrite(ExportArchive $archive, ?array $ownDatabase): array
    {
        $text = $archive->dataFile(ExportFormat::SETTINGS);
        $imported = [];

        if ($text !== null) {
            try {
                $decoded = json_decode($text, true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new TransferException('The settings in this export are not valid JSON, so the export is damaged. Nothing was imported.');
            }

            if (! is_array($decoded)) {
                throw new TransferException('The settings in this export are not a list of settings, so the export is damaged. Nothing was imported.');
            }

            // An export never carries database settings. Applying them could point this
            // install at someone else's database, so a file that has them is refused.
            if (array_key_exists('database', $decoded)) {
                throw new TransferException('The settings in this export include database settings, which an export never carries, so this file was not made by this application. Nothing was imported.');
            }

            try {
                $imported = $this->settings->check($decoded);
            } catch (InvalidArgumentException) {
                throw new TransferException('The settings in this export hold something this version does not accept, so nothing was imported.');
            }
        }

        $settings = $ownDatabase === null ? [] : ['database' => $ownDatabase];

        foreach ($this->settings->carriedFields() as $field) {
            if (array_key_exists($field, $imported)) {
                $settings[$field] = $imported[$field];
            }
        }

        try {
            return $this->settings->check($settings);
        } catch (InvalidArgumentException) {
            throw new TransferException('The database settings of this install cannot be used, so nothing was imported.');
        }
    }

    /**
     * The text of the new branding.json, or null when the export has none.
     *
     * @throws TransferException
     */
    private function accentToWrite(ExportArchive $archive): ?string
    {
        $text = $archive->dataFile(ExportFormat::BRANDING);

        if ($text === null) {
            return null;
        }

        try {
            $decoded = json_decode($text, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }

        if (! is_array($decoded)
            || array_keys($decoded) !== ['accent']
            || ! is_string($decoded['accent'])
            || preg_match('/^#[0-9a-f]{6}$/iD', $decoded['accent']) !== 1) {
            throw new TransferException('The accent color in this export is not a color this version accepts, so the export is damaged. Nothing was imported.');
        }

        // Written as Branding writes it.
        return json_encode(['accent' => strtolower($decoded['accent'])], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
    }

    /**
     * The logo to store, or null when the export has none or it is left out
     * (see checkedLogo(), which says what is done to it and why).
     *
     * @param  list<string>  $notes  gets a sentence for the person when the logo is left out
     *
     * @throws TransferException
     */
    private function logoToWrite(ExportArchive $archive, array &$notes): ?string
    {
        $png = $archive->dataFile(ExportFormat::LOGO);

        if ($png === null) {
            return null;
        }

        [$clean, $note] = self::checkedLogo($png, LogoImage::isAvailable());

        if ($note !== null) {
            $notes[] = $note;
            Log::warning('An imported logo was left out.', ['event' => 'import.logo_left_out']);
        }

        return $clean;
    }

    /**
     * The logo to store for the logo an export carries, and a note for the
     * person when it is left out.
     *
     * The export's file is checked first (it must be what Branding keeps: a PNG
     * of at most 1024 pixels on its longest side), then drawn again by
     * LogoImage, exactly as an uploaded logo is, and the new picture is what is
     * stored: the file's own bytes never are. So a file that only looks like a
     * PNG is refused, and anything a real picture carried besides its pixels (a
     * comment, or a script after the end of the picture) is gone.
     *
     * Where PHP cannot process pictures (no gd extension) the logo cannot be
     * drawn again, so it is not kept at all: the result is null and a note. The
     * rest of the import goes on, because a restore must not fail over a logo.
     *
     * @param  bool  $canProcess  whether this PHP can draw pictures (LogoImage::isAvailable(); a test passes false)
     * @return array{0: string|null, 1: string|null} the PNG to store or null, and the note or null
     *
     * @throws TransferException the file is not a picture this version keeps
     */
    public static function checkedLogo(string $png, bool $canProcess): array
    {
        $size = str_starts_with($png, "\x89PNG\r\n\x1a\n") ? @getimagesizefromstring($png) : false;

        if ($size === false
            || $size[2] !== IMAGETYPE_PNG
            || $size[0] < 1 || $size[1] < 1
            || max($size[0], $size[1]) > LogoImage::MAX_SIDE) {
            throw new TransferException('The logo in this export is not a PNG picture of the size this version keeps, so the export is damaged. Nothing was imported.');
        }

        if (! $canProcess) {
            return [null, 'The logo was not brought in, because this server cannot check pictures (PHP has no gd extension). Everything else was. Upload the logo again in Settings > Branding once the extension is on.'];
        }

        try {
            return [LogoImage::reencodeBytes($png), null];
        } catch (InvalidLogoException) {
            throw new TransferException('The logo in this export could not be read as a picture, so the export is damaged. Nothing was imported.');
        }
    }

    /**
     * The stores the export's stored files go into, by name, after checking
     * that each is registered here and that no file's place already holds
     * different bytes. (No size limit: see the class description.)
     *
     * @return array<string, FileStore>
     *
     * @throws TransferException
     */
    private function storesToWrite(ExportArchive $archive): array
    {
        $stores = [];

        foreach ($archive->manifest()->storedFiles as $name => $hashes) {
            $store = FileStores::find($name);

            if ($store === null) {
                throw new TransferException(sprintf(
                    'This export holds stored files of a kind ("%s") that this version of %s does not keep, so nothing was imported. Export and import between the same version.',
                    $name,
                    config('anvil.name')
                ));
            }

            foreach ($hashes as $hash) {
                if ($store->has($hash) && ! $store->matches($hash)) {
                    throw new TransferException('The data folder already holds a damaged copy of a stored file of "'.$name.'" ('.$hash.'), so nothing was imported. Remove it, then import again.');
                }
            }

            $stores[$name] = $store;
        }

        return $stores;
    }

    /**
     * Put every stored file back, checking each against its SHA-256 as it is
     * written. A new file is noted in $changes first, so a failure later
     * removes it again; a file the store held already is not touched.
     *
     * @param  array<string, FileStore>  $stores
     *
     * @throws TransferException|StorageException
     */
    private function writeStoredFiles(ExportArchive $archive, array $stores, FileChanges $changes): void
    {
        foreach ($stores as $name => $store) {
            foreach ($archive->manifest()->storedFiles[$name] as $hash) {
                if ($store->matches($hash)) {
                    continue;
                }

                $changes->remember($store->path($hash));
                $stream = $archive->storedStream($name, $hash);

                try {
                    $store->putStream($stream, $hash, limited: false);
                } finally {
                    fclose($stream);
                }
            }
        }
    }

    /**
     * Insert one table's rows and return how many.
     *
     * @throws TransferException
     */
    private function insertTable(Connection $database, TableInfo $table, ExportArchive $archive): int
    {
        $entry = $archive->manifest()->table($table->name);

        if ($entry === null) {
            throw new TransferException('The export has no entry for the table "'.$table->name.'".');
        }

        $codec = new RowCodec($table->name, $entry['columns'], $entry['binary_columns']);
        $writer = new TableWriter($database, $table->name, count($entry['columns']));

        if ($table->selfReferences === []) {
            foreach ($archive->lines($table->name) as $number => $line) {
                $writer->add($codec->decode($line, $number));
            }
        } else {
            $this->insertParentsFirst($table, $codec, $archive, $writer);
        }

        $count = $writer->finish();

        if ($count !== $entry['rows']) {
            throw new TransferException('The table "'.$table->name.'" does not hold the number of rows the manifest says, so the export is damaged. Nothing was imported.');
        }

        return $count;
    }

    /**
     * A table with a foreign key to itself (a parent account, say): a row can
     * go in only after the row it points to. A row whose parent is not in yet
     * waits, filed under the parent it is missing, and goes in as soon as that
     * parent does. A row that points to itself needs no wait.
     *
     * Rows still waiting at the end wait on each other: two rows that each
     * name the other (the two sides of a transfer), or a longer loop. They go
     * in with those links empty, and each gets its links once all of them are
     * in. A row that points at a row in neither the table nor the loop points
     * outside the export, which is then damaged.
     *
     * Each row is looked at a few times at most, so a long chain of parents
     * costs no more than a short one.
     *
     * @throws TransferException
     */
    private function insertParentsFirst(TableInfo $table, RowCodec $codec, ExportArchive $archive, TableWriter $writer): void
    {
        /** @var array<string, true> $present "foreign key|key" of every row added so far */
        $present = [];
        /** @var array<string, list<array<string, string|null>>> $waiting rows by the "foreign key|key" they are missing */
        $waiting = [];

        foreach ($archive->lines($table->name) as $number => $line) {
            $ready = [$codec->decode($line, $number)];

            while ($ready !== []) {
                $row = array_pop($ready);
                $missing = self::missingParent($table, $row, $present);

                if ($missing !== null) {
                    $waiting[$missing][] = $row;

                    continue;
                }

                $writer->add($row);

                // This row may be the parent that others were waiting for.
                foreach ($table->selfReferences as $index => $reference) {
                    $key = self::key($row, $reference['references']);

                    if ($key === null) {
                        continue;
                    }

                    $present[$index.'|'.$key] = true;

                    foreach ($waiting[$index.'|'.$key] ?? [] as $released) {
                        $ready[] = $released;
                    }

                    unset($waiting[$index.'|'.$key]);
                }
            }
        }

        if ($waiting === []) {
            return;
        }

        $loop = array_merge(...array_values($waiting));
        /** @var array<string, true> $inLoop "foreign key|key" of every row still waiting */
        $inLoop = [];

        foreach ($loop as $row) {
            foreach ($table->selfReferences as $index => $reference) {
                $key = self::key($row, $reference['references']);

                if ($key !== null) {
                    $inLoop[$index.'|'.$key] = true;
                }
            }
        }

        // Every waiting row is checked before any of them goes in.
        $rows = [];
        $links = [];

        foreach ($loop as $row) {
            $later = [];

            foreach ($table->selfReferences as $index => $reference) {
                $parent = self::key($row, $reference['columns']);

                if ($parent === null || $parent === self::key($row, $reference['references']) || isset($present[$index.'|'.$parent])) {
                    continue;
                }

                if (! isset($inLoop[$index.'|'.$parent])) {
                    throw new TransferException('Some rows of the table "'.$table->name.'" point at a row that is not in the export, so the export is damaged. Nothing was imported.');
                }

                // The row's own key for this link, to find it again, and the link's columns, set together later.
                $where = array_combine($reference['references'], array_map(fn (string $column) => $row[$column], $reference['references']));
                $values = array_combine($reference['columns'], array_map(fn (string $column) => $row[$column], $reference['columns']));
                $later[] = [$where, $values];

                foreach ($reference['columns'] as $column) {
                    $row[$column] = null;
                }
            }

            $rows[] = $row;
            $links[] = $later;
        }

        foreach ($rows as $row) {
            $writer->add($row);
        }

        foreach (array_merge(...$links) as [$where, $values]) {
            $writer->update($where, $values);
        }
    }

    /**
     * The first parent this row points to (within the table) that has not been
     * added yet, as "foreign key|key", or null when every parent is in, the row
     * points to itself, or the foreign key is empty.
     *
     * @param  array<string, string|null>  $row
     * @param  array<string, true>  $present
     */
    private static function missingParent(TableInfo $table, array $row, array $present): ?string
    {
        foreach ($table->selfReferences as $index => $reference) {
            $parent = self::key($row, $reference['columns']);

            if ($parent === null || $parent === self::key($row, $reference['references']) || isset($present[$index.'|'.$parent])) {
                continue;
            }

            return $index.'|'.$parent;
        }

        return null;
    }

    /**
     * The values of some columns of a row as one comparable text, or null if
     * any of them is null (a foreign key with a null part points at nothing).
     *
     * @param  array<string, string|null>  $row
     * @param  list<string>  $columns
     */
    private static function key(array $row, array $columns): ?string
    {
        $values = [];

        foreach ($columns as $column) {
            $value = $row[$column] ?? null;

            if ($value === null) {
                return null;
            }

            $values[] = $value;
        }

        return json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: null;
    }

    private function databaseProblem(Throwable $exception): TransferException
    {
        Log::error('An import could not read the database.', ['error' => $exception::class, 'code' => (string) $exception->getCode()]);

        return new TransferException('The database could not be read, so nothing was imported.');
    }

    /** The message to show for whatever went wrong while the changes were being made. */
    private function explain(Throwable $exception): TransferException
    {
        if ($exception instanceof TransferException) {
            return $exception;
        }

        if ($exception instanceof StorageException) {
            return new TransferException($exception->getMessage().' Nothing was imported.');
        }

        // The text of a database error can name the host and the user, so only its kind is kept.
        Log::error('An import failed and was undone.', ['error' => $exception::class, 'code' => (string) $exception->getCode()]);

        return new TransferException('The import failed and was undone, so nothing was imported. The application log has the kind of error.');
    }
}
