<?php

namespace Anvil\Platform\Transfer;

use Anvil\Core\SchemaFingerprint;
use JsonException;

/**
 * manifest.json: what an export is and where it came from, and a SHA-256 of
 * every other file in the ZIP.
 *
 *     format              "anvil-export"
 *     format_version      1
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
    ) {}

    /** The manifest as the text that goes into the ZIP. */
    public function toJson(): string
    {
        return json_encode([
            'format' => ExportFormat::NAME,
            'format_version' => ExportFormat::VERSION,
            'product' => $this->product,
            'app_version' => $this->appVersion,
            'schema_fingerprint' => $this->schemaFingerprint,
            'schema_format' => $this->schemaFormat,
            'database_driver' => $this->databaseDriver,
            'created_at' => $this->createdAt,
            'migrations' => $this->migrations,
            'tables' => $this->tables,
            'files' => (object) $this->files,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
    }

    /**
     * @throws TransferException the text is not a manifest this version can use
     */
    public static function fromJson(string $json): self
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

        if ($version !== ExportFormat::VERSION) {
            throw new TransferException(sprintf(
                'This export uses format version %d. This version of the application reads only version %d, so nothing was imported. Export and import between the same version.',
                $version,
                ExportFormat::VERSION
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

        return new self(
            self::text($data, 'product'),
            $appVersion,
            $fingerprint,
            $format,
            $driver,
            self::text($data, 'created_at'),
            self::migrations($data['migrations'] ?? null),
            $tables,
            self::files($data['files'] ?? null, $tableFiles),
        );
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

    private static function damaged(string $what): TransferException
    {
        return new TransferException('The manifest in this file is damaged ('.$what.'), so it is not a usable export.');
    }
}
