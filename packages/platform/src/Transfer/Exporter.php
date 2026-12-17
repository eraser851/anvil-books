<?php

namespace Anvil\Platform\Transfer;

use Anvil\Core\Product;
use Anvil\Core\SchemaFingerprint;
use Anvil\Platform\Backup\SealedSecrets;
use Anvil\Platform\Branding;
use Anvil\Platform\DataDirectory;
use Anvil\Platform\Files\FileStores;
use Anvil\Platform\SettingsStore;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;
use ZipArchive;

/**
 * Makes an export: one ZIP file with every table the migrations create (found
 * from the live schema, see TableCatalog), the install's own files from the
 * data folder, and a manifest with a SHA-256 of everything else. The layout is
 * described in ExportFormat and in docs/backup-restore.md.
 *
 *  - All the rows are read inside one database transaction, so the tables agree
 *    with each other even while people are working. Rows are read a page at a
 *    time, in primary key order, and written to a temporary file per table, so
 *    a big table does not have to fit in memory.
 *  - settings.json goes in without its database section. An export never
 *    carries a database password; the install that imports keeps its own
 *    database settings. Password hashes of the accounts ARE in the users
 *    table, so that the owner can sign in again after moving.
 *  - The ZIP is built under a temporary name beside its destination and renamed
 *    when it is whole, so a failed export never leaves a half-made file under
 *    its real name. Files are private to their owner (mode 0600), and
 *    leftovers of an export that died half-way are swept up the next time.
 *  - The stored files of every store the product registers (see FileStores)
 *    go in as files/<store>/<sha256>, after the rows are read. Each is checked
 *    against its name first, and a file that fails stops the export: a backup
 *    that quietly carried a damaged file, or left it out, would be found out
 *    only when it is needed. A store's size limit is not checked here: it is
 *    for new files, and a file stored under an earlier, higher limit must
 *    still be backed up.
 *  - It never writes inside public/, whatever the destination says.
 *  - The application's secrets (see Anvil\Platform\Backup\SealedSecrets) go in
 *    only when the caller passes them, and only BackupService does, for the
 *    archive it seals at once. Settings > Export and anvil:export pass none.
 */
final class Exporter
{
    /** Rows read from the database at a time. */
    private const PAGE = 500;

    /** A leftover temporary file older than this (seconds) is deleted by the next export. */
    private const STALE_AFTER = 3600;

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly Branding $branding,
    ) {}

    /** The folder where exports are made when nobody names another: exports/ in the data folder. */
    public function folder(): string
    {
        return DataDirectory::path(ExportFormat::FOLDER);
    }

    /** A name for a new export file, like anvil-books-export-20261020-125900.zip (UTC). */
    public static function fileName(): string
    {
        return 'anvil-'.config('anvil.product').'-export-'.gmdate('Ymd-His').'.zip';
    }

    /**
     * Write an export to $destination, which must be a file that does not exist
     * yet, outside public/.
     *
     * @param  string|null  $connection  the database connection to export, or null for the default one
     * @param  array<string, string>  $secrets  the application's secrets, name => bytes (see Anvil\Platform\Backup\SealedSecrets): ONLY for the archive a backup seals at once (BackupService). An export never passes any. With none, the archive is format version 2, as before; with some, it is version 3 and holds data/secrets.json.
     *
     * @throws TransferException the export cannot be made; nothing is left at $destination
     */
    public function export(string $destination, ?string $connection = null, #[\SensitiveParameter] array $secrets = []): ExportSummary
    {
        ExportFormat::requireZipSupport();
        self::refuseInsidePublic($destination);

        // Checked before anything is written; a mistake here is the application's, not the person's.
        $secretsEntry = $secrets === [] ? null : SealedSecrets::encode($secrets);

        if (file_exists($destination)) {
            throw new TransferException('A file with that name already exists, so it was not replaced. Choose another name.');
        }

        $folder = dirname($destination);
        $this->prepareFolder($folder);
        self::sweepStaleFiles($folder);

        $database = DB::connection($connection);
        $catalog = TableCatalog::read($database);
        $dataFiles = $this->dataFiles();

        $temporary = [];
        $zipPath = self::temporaryName($folder, 'zip');
        $zip = null;

        try {
            $fingerprint = SchemaFingerprint::compute($database);

            // One transaction, so every table is read as it was at the same moment.
            $written = $database->transaction(function () use ($database, $catalog, $folder, &$temporary): array {
                return $this->writeTables($database, $catalog, $folder, $temporary);
            });

            $files = [];
            $tables = [];
            $counts = [];

            foreach ($written as $entry) {
                $table = $entry['table'];
                $file = ExportFormat::tableFile($table->name);

                $files[$file] = (string) hash_file('sha256', $entry['path']);
                $counts[$table->name] = $entry['rows'];
                $tables[] = [
                    'name' => $table->name,
                    'rows' => $entry['rows'],
                    'columns' => $table->columns,
                    'binary_columns' => $table->binaryColumns,
                    'file' => $file,
                ];
            }

            if ($secretsEntry !== null) {
                $dataFiles[ExportFormat::SECRETS] = $secretsEntry;
            }

            foreach ($dataFiles as $path => $contents) {
                $files[$path] = hash('sha256', $contents);
            }

            // After the rows: a file added while they were read is carried too, and a
            // row read is never missing its file because the file came later.
            [$storedFiles, $storedPaths] = $this->storedFiles();

            $manifest = new Manifest(
                (string) config('anvil.product'),
                self::appVersion(),
                $fingerprint,
                SchemaFingerprint::FORMAT,
                $database->getDriverName(),
                gmdate('Y-m-d\TH:i:s\Z'),
                TableCatalog::migrationLog($database),
                $tables,
                $files,
                $storedFiles,
                $secretsEntry === null ? ExportFormat::VERSION : ExportFormat::SECRETS_VERSION,
            );

            $zip = $this->buildZip($zipPath, $manifest, $written, $dataFiles, $storedPaths);

            if (! $zip->close()) {
                $zip = null;

                throw new TransferException('The export file could not be written. Check that there is free space and that this site may write to the folder.');
            }

            $zip = null;

            // Owner only, from the moment it has its real name.
            @chmod($zipPath, 0600);

            if (! @rename($zipPath, $destination)) {
                throw new TransferException('The export file could not be put in place. Check that this site may write to the folder.');
            }

            clearstatcache(true, $destination);

            return new ExportSummary($destination, (int) filesize($destination), $counts, array_keys($dataFiles), $fingerprint, $manifest->storedCounts());
        } catch (TransferException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // A database error can name the host and the user, so only its kind is kept.
            report(new TransferException('An export failed with '.$exception::class.' (code '.$exception->getCode().').'));

            throw new TransferException('The export could not be made. Nothing was written. If this keeps happening, check that the database can be read and that there is free space.');
        } finally {
            if ($zip !== null) {
                @$zip->unchangeAll();
                @$zip->close();
            }

            foreach ($temporary as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }

            if (is_file($zipPath)) {
                @unlink($zipPath);
            }
        }
    }

    /**
     * Delete leftovers of exports that never finished from a folder: files that
     * start with ExportFormat::TEMPORARY_PREFIX and are more than an hour old.
     * They can hold password hashes, so they are not left lying around.
     */
    public static function sweepStaleFiles(string $folder): void
    {
        // Not glob(): a folder name with brackets in it would be read as a pattern.
        foreach (@scandir($folder) ?: [] as $name) {
            $path = $folder.DIRECTORY_SEPARATOR.$name;

            if (str_starts_with($name, ExportFormat::TEMPORARY_PREFIX) && is_file($path) && (int) @filemtime($path) < time() - self::STALE_AFTER) {
                @unlink($path);
            }
        }
    }

    /**
     * The name of a temporary file in a folder. It is hidden and carries the
     * export prefix, so sweepStaleFiles() can find it.
     */
    public static function temporaryName(string $folder, string $kind): string
    {
        return $folder.DIRECTORY_SEPARATOR.ExportFormat::TEMPORARY_PREFIX.bin2hex(random_bytes(8)).'.'.$kind;
    }

    /**
     * Refuse a destination that is inside public/, which the web server hands
     * out. Both the path as given and the real path (links followed) are checked.
     *
     * @throws TransferException
     */
    public static function refuseInsidePublic(string $destination): void
    {
        $public = self::resolve(public_path());
        $target = self::resolve($destination);

        if ($target === $public || str_starts_with($target, $public.'/')) {
            throw new TransferException('An export holds the password hashes of the accounts and all of the '.Product::word('organization').' data, so it is never written inside the public folder, where the web server could hand it out.');
        }
    }

    /**
     * The tables, one temporary file each.
     *
     * @param  list<string>  $temporary  filled with every temporary file made, so the caller can delete them
     * @return list<array{table: TableInfo, rows: int, path: string}>
     */
    private function writeTables(Connection $database, TableCatalog $catalog, string $folder, array &$temporary): array
    {
        $written = [];

        foreach ($catalog->tables() as $table) {
            $path = self::temporaryName($folder, 'table');
            $temporary[] = $path;

            $written[] = ['table' => $table, 'rows' => $this->writeTable($database, $table, $path), 'path' => $path];
        }

        return $written;
    }

    /** One table's rows, a line each, in primary key order. Returns how many rows. */
    private function writeTable(Connection $database, TableInfo $table, string $path): int
    {
        $handle = @fopen($path, 'xb');

        if ($handle === false) {
            throw new TransferException('A temporary file for the export could not be created. Check that this site may write to the folder.');
        }

        @chmod($path, 0600);

        $codec = new RowCodec($table->name, $table->columns, $table->binaryColumns);
        $count = 0;
        $offset = 0;

        try {
            do {
                $query = $database->table($table->name)->select($table->columns);

                foreach ($table->orderBy() as $column) {
                    $query->orderBy($column);
                }

                $rows = $query->limit(self::PAGE)->offset($offset)->get();

                foreach ($rows as $row) {
                    $line = $codec->encode((array) $row)."\n";

                    if (@fwrite($handle, $line) !== strlen($line)) {
                        throw new TransferException('The export could not be written. Check that there is free space.');
                    }

                    $count++;
                }

                $offset += self::PAGE;
            } while ($rows->count() === self::PAGE);
        } finally {
            fclose($handle);
        }

        return $count;
    }

    /**
     * The data-folder files that belong to the install, by their path in the ZIP.
     *
     * @return array<string, string>
     */
    private function dataFiles(): array
    {
        $files = [];

        $settings = $this->settingsContents();

        if ($settings !== null) {
            $files[ExportFormat::SETTINGS] = $settings;
        }

        // The accent, written as Branding writes it, so a file made by Branding comes back byte for byte.
        $accent = $this->branding->read();

        if ($accent !== []) {
            $files[ExportFormat::BRANDING] = json_encode($accent, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
        }

        $logo = $this->branding->logoContents();

        if ($logo !== null) {
            $files[ExportFormat::LOGO] = $logo;
        }

        return $files;
    }

    /**
     * The stored files of every registered store: the manifest's list (store =>
     * sorted checksums) and where each file is (path in the ZIP => path on disk).
     * Every file is read once to check it against its name.
     *
     * @return array{0: array<string, list<string>>, 1: array<string, string>}
     *
     * @throws TransferException a file does not match its name, or there are more than an export holds
     */
    private function storedFiles(): array
    {
        $stores = [];
        $paths = [];
        $total = 0;

        foreach (FileStores::all() as $name => $store) {
            $hashes = $store->hashes();
            $total += count($hashes);

            if ($total > ExportFormat::MAX_STORED_FILES) {
                throw new TransferException(sprintf('There are more than %d stored files, more than an export can hold, so nothing was exported.', ExportFormat::MAX_STORED_FILES));
            }

            foreach ($hashes as $hash) {
                $path = $store->path($hash);

                if (! $store->matches($hash)) {
                    throw new TransferException('A stored file of "'.$name.'" in the data folder ('.$hash.') no longer matches its checksum, so it is damaged and nothing was exported. Put back a good copy of it, or remove it and what uses it, then export again.');
                }

                $paths[ExportFormat::storedFile($name, $hash)] = $path;
            }

            $stores[$name] = $hashes;
        }

        return [$stores, $paths];
    }

    /**
     * settings.json without its database section, or null when there is
     * nothing to carry. A file that is there but cannot be read stops the
     * export: leaving it out would make a backup that quietly lacks it.
     */
    private function settingsContents(): ?string
    {
        if (! $this->settings->exists()) {
            return null;
        }

        $saved = $this->settings->read();

        if ($saved === []) {
            throw new TransferException('The settings file in the data folder could not be read, so nothing was exported. Fix or remove it, then export again.');
        }

        unset($saved['database']);

        try {
            $clean = $this->settings->check($saved);
        } catch (InvalidArgumentException) {
            throw new TransferException('The settings file in the data folder holds something this version does not accept, so nothing was exported.');
        }

        if ($clean === []) {
            return null;
        }

        return json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
    }

    /**
     * @param  list<array{table: TableInfo, rows: int, path: string}>  $written
     * @param  array<string, string>  $dataFiles
     * @param  array<string, string>  $storedPaths  path in the ZIP => path on disk
     */
    private function buildZip(string $zipPath, Manifest $manifest, array $written, array $dataFiles, array $storedPaths = []): ZipArchive
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new TransferException('The export file could not be created. Check that this site may write to the folder.');
        }

        $added = $zip->addFromString(ExportFormat::MANIFEST, $manifest->toJson());

        foreach ($written as $entry) {
            $added = $added && $zip->addFile($entry['path'], ExportFormat::tableFile($entry['table']->name));
        }

        foreach ($dataFiles as $path => $contents) {
            $added = $added && $zip->addFromString($path, $contents);
        }

        // Stored files are mostly pictures and PDFs, compressed already: stored as they are.
        foreach ($storedPaths as $entry => $source) {
            $added = $added && $zip->addFile($source, $entry) && $zip->setCompressionName($entry, ZipArchive::CM_STORE);
        }

        if (! $added) {
            @$zip->unchangeAll();
            @$zip->close();

            throw new TransferException('A file could not be added to the export. Check that there is free space.');
        }

        return $zip;
    }

    private function prepareFolder(string $folder): void
    {
        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new TransferException('The folder for the export could not be created. Check that this site may write there.');
        }

        if (! is_writable($folder)) {
            throw new TransferException('The folder for the export cannot be written to.');
        }
    }

    private static function appVersion(): ?string
    {
        $version = config('anvil.version');

        return is_string($version) && $version !== '' ? $version : null;
    }

    /**
     * A path made absolute and plain: slashes forward, "." and ".." worked out,
     * and links followed as far as the folders exist. On Windows it is lower
     * case, because the file system ignores case.
     */
    private static function resolve(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        if (preg_match('~^(/|[A-Za-z]:/)~', $path) !== 1) {
            $path = str_replace('\\', '/', (string) getcwd()).'/'.$path;
        }

        $root = str_starts_with($path, '/') ? '/' : '';
        $parts = [];

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        $plain = $root.implode('/', $parts);

        // Follow links in the part that exists; keep the rest as written.
        $probe = $plain;
        $rest = [];

        while ($probe !== '' && realpath($probe) === false) {
            $parent = str_replace('\\', '/', dirname($probe));

            if ($parent === $probe) {
                break;
            }

            array_unshift($rest, basename($probe));
            $probe = $parent;
        }

        $real = realpath($probe);
        $resolved = $real === false ? $plain : rtrim(str_replace('\\', '/', $real), '/').($rest === [] ? '' : '/'.implode('/', $rest));

        return PHP_OS_FAMILY === 'Windows' ? strtolower($resolved) : $resolved;
    }
}
