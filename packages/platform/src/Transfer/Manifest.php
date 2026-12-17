<?php

namespace Anvil\Platform\Transfer;

use Anvil\Core\SchemaFingerprint;
use Anvil\Platform\Files\FileStore;
use Anvil\Platform\Files\FileStores;
use JsonException;

/**
 * manifest.json: what an export is and where it came from, and a SHA-256 of
 * every other file in the ZIP.
 *
 *     format              "anvil-export"
 *     format_version      2 (an import also reads 1); 3 only for the archive inside
 *                         a backup that carries secrets (see ExportFormat)
 *     product             the product key of the install that made it, such as "books"
 *     app_version         that install's version, or null when it has none yet
 *     schema_fingerprint  the schema fingerprint of the database it was read from
 *     schema_format       the version of the fingerprint's rules (informational)
 *     database_driver     sqlite, mysql or mariadb: where it came from, for the record
 *     created_at          UTC, like 2026-10-20T12:00:00Z
 *     migrations          the names of the migrations that had run, sorted
 *     tables              per table: name, rows, columns (the order of the values
 *                         in each row), binary_columns (stored as base64) and file
 *     files               path in the ZIP => SHA-256, for every file but this one
 *                         and the stored files (data/secrets.json included, in
 *                         version 3)
 *     stored_files        (version 2, only when the product registers a store)
 *                         store name => the sorted list of the SHA-256 of each of
 *                         its files; each is in the ZIP at files/<store>/<sha256>,
 *                         so its name is its checksum
 *
 * An import reads the manifest first and trusts none of it: every field is
 * checked for its kind and its limits before anything is compared or written.
 * A table name is used in a ZIP entry name, so it is held to
 * ExportFormat::isTableName(). Messages name fields and files that were checked,
 * and never repeat what the file said.
 */
final class Manifest
{
    /**
     * @param  list<string>  $migrations
     * @param  list<array{name: string, rows: int, columns: list<string>, binary_columns: list<string>, file: string}>  $tables
     * @param  array<string, string>  $files  path in the ZIP => SHA-256 (64 lower-case hex digits)
     * @param  array<string, list<string>>  $storedFiles  store name => the SHA-256 of each of its files, sorted
     * @param  int  $formatVersion  the layout version the manifest says (an export is always written in ExportFormat::VERSION)
     */
    public function __construct(
        public readonly string $product,
        public readonly ?string $appVersion,
        public readonly string $schemaFingerprint,
        public readonly int $schemaFormat,
        public readonly string $databaseDriver,
        public readonly string $createdAt,
        public readonly array $migrations,
        public readonly array $tables,
        public readonly array $files,
        public readonly array $storedFiles = [],
        public readonly int $formatVersion = ExportFormat::VERSION,
    ) {}

    /** The manifest as the text that goes into the ZIP. */
    public function toJson(): string
    {
        $data = [
            'format' => ExportFormat::NAME,
            'format_version' => $this->formatVersion,
            'product' => $this->product,
            'app_version' => $this->appVersion,
            'schema_fingerprint' => $this->schemaFingerprint,
            'schema_format' => $this->schemaFormat,
            'database_driver' => $this->databaseDriver,
            'created_at' => $this->createdAt,
            'migrations' => $this->migrations,
            'tables' => $this->tables,
            'files' => (object) $this->files,
        ];

        // Only a product that registers a store writes the field, so an install
        // without one writes what version 1 wrote, apart from the version.
        if ($this->storedFiles !== []) {
            $data['stored_files'] = (object) $this->storedFiles;
        }

        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
    }

    /**
     * @param  bool  $secretsAllowed  whether this is the archive inside a backup being opened, which may be version 3 and carry secrets (ExportFormat::SECRETS_VERSION); an import never allows it
     *
     * @throws TransferException the text is not a manifest this version can use
     */
    public static function fromJson(string $json, bool $secretsAllowed = false): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new TransferException('The manifest in this file is not valid JSON, so the file is not a usable export.');
        }

        if (! is_array($data) || ($data['format'] ?? null) !== ExportFormat::NAME) {
            throw new TransferException('This file is not an Anvil export.');
        }

        // The version comes before everything else, so a newer layout is reported
        // as a newer layout and not as a damaged file.
        $version = $data['format_version'] ?? null;

        if (! is_int($version)) {
            throw self::damaged('the field "format_version" is missing or is not a number');
        }

        $readable = $secretsAllowed ? [...ExportFormat::READABLE_VERSIONS, ExportFormat::SECRETS_VERSION] : ExportFormat::READABLE_VERSIONS;

        if (! in_array($version, $readable, true)) {
            $last = array_pop($readable);

            throw new TransferException(sprintf(
                'This export uses format version %d. This version of the application reads only versions %s, so nothing was imported. Export and import between the same version.',
                $version,
                ($readable === [] ? '' : implode(', ', $readable).' and ').$last
            ));
        }

        $fingerprint = self::text($data, 'schema_fingerprint');

        if (preg_match('/^[0-9a-f]{64}$/D', $fingerprint) !== 1) {
            throw self::damaged('the field "schema_fingerprint" is not 64 hexadecimal digits');
        }

        $driver = self::text($data, 'database_driver');

        if (! in_array($driver, SchemaFingerprint::ENGINES, true)) {
            throw self::damaged('the field "database_driver" is not '.implode(', ', SchemaFingerprint::ENGINES));
        }

        $appVersion = $data['app_version'] ?? null;

        if ($appVersion !== null && (! is_string($appVersion) || strlen($appVersion) > 64)) {
            throw self::damaged('the field "app_version" is not text or null');
        }

        $format = $data['schema_format'] ?? null;

        if (! is_int($format)) {
            throw self::damaged('the field "schema_format" is missing or is not a number');
        }

        [$tables, $tableFiles] = self::tables($data['tables'] ?? null);

        if (array_key_exists('stored_files', $data) && $version < ExportFormat::STORED_FILES_SINCE) {
            throw self::damaged('a version '.$version.' export never holds stored files');
        }

        $files = self::files($data['files'] ?? null, $tableFiles);

        // Secrets go with version 3 and version 3 with secrets, both ways, so one cannot travel without the other.
        if (isset($files[ExportFormat::SECRETS]) !== ($version === ExportFormat::SECRETS_VERSION)) {
            throw self::damaged($version === ExportFormat::SECRETS_VERSION
                ? 'a version '.$version.' archive always holds secrets'
                : 'a version '.$version.' export never holds secrets');
        }

        return new self(
            self::text($data, 'product'),
            $appVersion,
            $fingerprint,
            $format,
            $driver,
            self::text($data, 'created_at'),
            self::migrations($data['migrations'] ?? null),
            $tables,
            $files,
            self::storedFiles($data['stored_files'] ?? []),
            $version,
        );
    }

    /** Whether the archive carries the application's secrets (only ever inside a backup). */
    public function hasSecrets(): bool
    {
        return isset($this->files[ExportFormat::SECRETS]);
    }

    /**
     * Every stored file as its path in the ZIP => its SHA-256 (the last part of
     * its path).
     *
     * @return array<string, string>
     */
    public function storedPaths(): array
    {
        $paths = [];

        foreach ($this->storedFiles as $store => $hashes) {
            foreach ($hashes as $hash) {
                $paths[ExportFormat::storedFile($store, $hash)] = $hash;
            }
        }

        return $paths;
    }

    /**
     * How many stored files each store has.
     *
     * @return array<string, int>
     */
    public function storedCounts(): array
    {
        return array_map('count', $this->storedFiles);
    }

    /**
     * The entry of one table, or null when the export has none.
     *
     * @return array{name: string, rows: int, columns: list<string>, binary_columns: list<string>, file: string}|null
     */
    public function table(string $name): ?array
    {
        foreach ($this->tables as $table) {
            if ($table['name'] === $name) {
                return $table;
            }
        }

        return null;
    }

    /** @return list<string> */
    public function tableNames(): array
    {
        return array_map(static fn (array $table): string => $table['name'], $this->tables);
    }

    /**
     * A text from the manifest, for a message, or null if it is not a plain
     * label (letters, digits and . + _ -). The manifest is not trusted, so
     * nothing else is repeated in a message or on a screen.
     */
    public static function label(?string $text): ?string
    {
        return $text !== null && preg_match('/^[A-Za-z0-9._+-]{1,64}$/D', $text) === 1 ? $text : null;
    }

    /** @param array<string, mixed> $data */
    private static function text(array $data, string $field): string
    {
        $value = $data[$field] ?? null;

        if (! is_string($value) || $value === '' || strlen($value) > 255) {
            throw self::damaged('the field "'.$field.'" is missing or is not text');
        }

        return $value;
    }

    /** @return list<string> */
    private static function migrations(mixed $list): array
    {
        if (! is_array($list) || ! array_is_list($list) || count($list) > 10000) {
            throw self::damaged('the field "migrations" is not a list');
        }

        foreach ($list as $name) {
            if (! is_string($name) || $name === '' || strlen($name) > 255) {
                throw self::damaged('the field "migrations" holds something that is not a name');
            }
        }

        return $list;
    }

    /**
     * @return array{0: list<array{name: string, rows: int, columns: list<string>, binary_columns: list<string>, file: string}>, 1: list<string>}
     */
    private static function tables(mixed $list): array
    {
        if (! is_array($list) || ! array_is_list($list) || count($list) > ExportFormat::MAX_ENTRIES) {
            throw self::damaged('the field "tables" is not a list');
        }

        $tables = [];
        $names = [];
        $files = [];

        foreach ($list as $table) {
            if (! is_array($table) || ! is_string($table['name'] ?? null) || ! ExportFormat::isTableName($table['name'])) {
                throw self::damaged('a table in the list has no usable name');
            }

            $name = $table['name'];

            if (isset($names[$name])) {
                throw self::damaged('the table "'.$name.'" is listed twice');
            }

            $names[$name] = true;

            if (! is_int($table['rows'] ?? null) || $table['rows'] < 0) {
                throw self::damaged('the row count of the table "'.$name.'" is not a number');
            }

            $columns = self::columns($table['columns'] ?? null, $name, 'columns', false);
            $binary = self::columns($table['binary_columns'] ?? null, $name, 'binary_columns', true);

            if (array_diff($binary, $columns) !== []) {
                throw self::damaged('the table "'.$name.'" lists a binary column that is not one of its columns');
            }

            if (($table['file'] ?? null) !== ExportFormat::tableFile($name)) {
                throw self::damaged('the file of the table "'.$name.'" is not where it should be');
            }

            $files[] = ExportFormat::tableFile($name);
            $tables[] = [
                'name' => $name,
                'rows' => $table['rows'],
                'columns' => $columns,
                'binary_columns' => $binary,
                'file' => ExportFormat::tableFile($name),
            ];
        }

        return [$tables, $files];
    }

    /** @return list<string> */
    private static function columns(mixed $list, string $table, string $field, bool $mayBeEmpty): array
    {
        if (! is_array($list) || ! array_is_list($list) || ($list === [] && ! $mayBeEmpty)) {
            throw self::damaged('the table "'.$table.'" has no usable list in "'.$field.'"');
        }

        foreach ($list as $column) {
            if (! is_string($column) || $column === '' || strlen($column) > 255) {
                throw self::damaged('the table "'.$table.'" has a column that is not a name');
            }
        }

        if (count(array_unique($list)) !== count($list)) {
            throw self::damaged('the table "'.$table.'" lists a column twice');
        }

        return $list;
    }

    /**
     * @param  list<string>  $tableFiles
     * @return array<string, string>
     */
    private static function files(mixed $map, array $tableFiles): array
    {
        if (! is_array($map)) {
            throw self::damaged('the field "files" is not a list of checksums');
        }

        $files = [];

        foreach ($map as $path => $hash) {
            $path = (string) $path;

            if (! ExportFormat::isKnownFile($path)) {
                throw self::damaged('the field "files" names a file an export never holds');
            }

            if (! is_string($hash) || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1) {
                throw self::damaged('the checksum of "'.$path.'" is not 64 hexadecimal digits');
            }

            $files[$path] = $hash;
        }

        foreach ($tableFiles as $path) {
            if (! isset($files[$path])) {
                throw self::damaged('the field "files" has no checksum for "'.$path.'"');
            }
        }

        // A table file must belong to a table of the list.
        foreach (array_keys($files) as $path) {
            if (str_starts_with($path, 'tables/') && ! in_array($path, $tableFiles, true)) {
                throw self::damaged('the field "files" has a table file that no table in the list owns');
            }
        }

        return $files;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function storedFiles(mixed $map): array
    {
        if (! is_array($map) || ($map !== [] && array_is_list($map))) {
            throw self::damaged('the field "stored_files" is not a list of stores');
        }

        $stores = [];
        $total = 0;

        foreach ($map as $store => $hashes) {
            $store = (string) $store;

            if (! FileStores::isName($store)) {
                throw self::damaged('the field "stored_files" names a store that cannot be one');
            }

            if (! is_array($hashes) || ! array_is_list($hashes)) {
                throw self::damaged('the stored files of "'.$store.'" are not a list');
            }

            $total += count($hashes);

            if ($total > ExportFormat::MAX_STORED_FILES) {
                throw self::damaged('the field "stored_files" lists more files than an export holds');
            }

            foreach ($hashes as $hash) {
                if (! is_string($hash) || ! FileStore::isHash($hash)) {
                    throw self::damaged('a stored file of "'.$store.'" is not named by 64 hexadecimal digits');
                }
            }

            $sorted = $hashes;
            sort($sorted, SORT_STRING);

            if ($sorted !== $hashes || count(array_unique($hashes)) !== count($hashes)) {
                throw self::damaged('the stored files of "'.$store.'" are not listed once each, in order');
            }

            $stores[$store] = $hashes;
        }

        ksort($stores, SORT_STRING);

        return $stores;
    }

    private static function damaged(string $what): TransferException
    {
        return new TransferException('The manifest in this file is damaged ('.$what.'), so it is not a usable export.');
    }
}
