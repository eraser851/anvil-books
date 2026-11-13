<?php

namespace Anvil\Core;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * An engine-neutral description of the live database layout, and a SHA-256
 * hash of it (the "schema fingerprint").
 *
 * The description is built only from what Laravel's schema inspection reports
 * ({@see Builder::getTables()}, getColumns(),
 * getIndexes() and getForeignKeys()), then normalized so that SQLite, MySQL 8
 * and MariaDB 11.8 are meant to produce the same text for the same migrations.
 * The hash is taken over canonical JSON: fixed key order, sorted lists, no
 * whitespace, slashes and Unicode left as they are.
 *
 * STATUS: the cross-engine equality is designed, not proven. It has been
 * verified on SQLite only. The MySQL and MariaDB rules below come from reading
 * Laravel's grammars and the engines' documented behavior, and they are covered
 * by unit tests that use hand-written samples, not by a run against a server.
 *
 * What the description contains
 * -----------------------------
 * - Tables, sorted by name. Never included: Laravel's migrations table and the
 *   fingerprint table itself ({@see self::TABLE}).
 * - Per table: columns (sorted by name) with name, type family, nullability and
 *   normalized default; the primary key (column list); unique indexes and plain
 *   indexes (column lists, as two sorted lists); foreign keys (columns,
 *   referenced table and columns, on-delete rule).
 * - Not included, because engines disagree or report nothing: index and
 *   constraint names, collations, comments, column order, auto-increment flags,
 *   on-update rules, views, triggers, CHECK constraints.
 *
 * Type families (the "type" of a column)
 * ---------------------------------------
 * SQLite records only a loose declared type, so a family exists only where all
 * three engines can tell the difference. Native types are matched in lower
 * case, ignoring the length, precision and the words unsigned, signed and
 * zerofill.
 *
 *   family     native types
 *   ---------  ---------------------------------------------------------------
 *   integer    tinyint (any width except 1), smallint, mediumint, int, integer,
 *              bigint, year. SQLite declares every width as "integer", so
 *              widths and signedness are not part of the fingerprint.
 *   boolean    tinyint(1), bool, boolean. All three engines declare a Laravel
 *              boolean as tinyint(1).
 *   decimal    decimal, numeric, dec, fixed. SQLite keeps no precision or
 *              scale, so decimal(p,s) is not part of the fingerprint.
 *   float      float, double, double precision, real.
 *   string     char, varchar, nchar, nvarchar, character, character varying,
 *              enum, set, uuid, inet4, inet6. Lengths and the enum values are
 *              not part of the fingerprint.
 *   text       tinytext, text, mediumtext, longtext, clob, json, jsonb. JSON is
 *              stored as text by SQLite and as longtext by MariaDB, so it
 *              cannot be told from text there; MySQL's json type is folded in.
 *   date       date.
 *   time       time.
 *   datetime   datetime, timestamp. Fractional-second precision is ignored.
 *   binary     binary, varbinary, blob, tinyblob, mediumblob, longblob.
 *   geometry   geometry, point, linestring, polygon, multipoint,
 *              multilinestring, multipolygon, geometrycollection.
 *   other:X    anything else, kept as the lower-case base name X, so a new type
 *              shows up in a diff instead of being guessed.
 *
 * Defaults
 * --------
 * No default and DEFAULT NULL both give null (MariaDB reports the text NULL,
 * MySQL and SQLite report nothing). One pair of surrounding single quotes is
 * removed, because SQLite and MariaDB quote literals and MySQL does not. In
 * integer, decimal and float columns a number is written without a plus sign
 * and without trailing zeros (MySQL reports 0.00 for a decimal default of 0).
 * In boolean columns true and false become 1 and 0. In date, time and datetime
 * columns the current-time functions (CURRENT_TIMESTAMP, now(), their
 * parenthesized and precision forms, and the date and time variants) become
 * CURRENT_TIMESTAMP, CURRENT_DATE and CURRENT_TIME.
 *
 * Indexes
 * -------
 * MySQL and MariaDB silently create an index for a foreign key that has none,
 * named like the constraint. SQLite does not. That implicit index is left out,
 * so a foreign key without an explicit index gives the same description on all
 * three engines. An explicit index with another name is kept.
 *
 * Foreign key rules
 * -----------------
 * On-delete rules are lower case. "no action" and "restrict" are treated as
 * one rule, "restrict": MySQL reports an unspecified rule as NO ACTION and
 * MariaDB as RESTRICT, and InnoDB enforces both the same way. The other rules
 * are "cascade", "set null" and "set default".
 *
 * Changing any rule above changes {@see self::FORMAT}, which is part of the
 * hash, so the expected fingerprint must then be regenerated on purpose.
 */
final class SchemaFingerprint
{
    /** Version of the description and of the normalization rules. */
    public const FORMAT = 1;

    /** The table that records fingerprints. It is never part of a fingerprint. */
    public const TABLE = 'anvil_schema_fingerprint';

    /** Connection drivers whose schema can be fingerprinted. */
    public const ENGINES = ['sqlite', 'mysql', 'mariadb'];

    /** Native base type to type family. See the class description. */
    private const TYPE_FAMILIES = [
        'tinyint' => 'integer',
        'smallint' => 'integer',
        'mediumint' => 'integer',
        'int' => 'integer',
        'integer' => 'integer',
        'bigint' => 'integer',
        'int2' => 'integer',
        'int4' => 'integer',
        'int8' => 'integer',
        'year' => 'integer',
        'bool' => 'boolean',
        'boolean' => 'boolean',
        'decimal' => 'decimal',
        'numeric' => 'decimal',
        'dec' => 'decimal',
        'fixed' => 'decimal',
        'float' => 'float',
        'double' => 'float',
        'double precision' => 'float',
        'real' => 'float',
        'char' => 'string',
        'varchar' => 'string',
        'nchar' => 'string',
        'nvarchar' => 'string',
        'character' => 'string',
        'character varying' => 'string',
        'enum' => 'string',
        'set' => 'string',
        'uuid' => 'string',
        'inet4' => 'string',
        'inet6' => 'string',
        'tinytext' => 'text',
        'text' => 'text',
        'mediumtext' => 'text',
        'longtext' => 'text',
        'clob' => 'text',
        'json' => 'text',
        'jsonb' => 'text',
        'date' => 'date',
        'time' => 'time',
        'datetime' => 'datetime',
        'timestamp' => 'datetime',
        'binary' => 'binary',
        'varbinary' => 'binary',
        'blob' => 'binary',
        'tinyblob' => 'binary',
        'mediumblob' => 'binary',
        'longblob' => 'binary',
        'geometry' => 'geometry',
        'point' => 'geometry',
        'linestring' => 'geometry',
        'polygon' => 'geometry',
        'multipoint' => 'geometry',
        'multilinestring' => 'geometry',
        'multipolygon' => 'geometry',
        'geometrycollection' => 'geometry',
    ];

    /**
     * Describe the live schema of a connection.
     *
     * @return array{format: int, tables: list<array<string, mixed>>}
     */
    public static function describe(Connection $connection): array
    {
        $engine = $connection->getDriverName();

        if (! in_array($engine, self::ENGINES, true)) {
            throw new RuntimeException(sprintf(
                'The schema fingerprint supports %s. This connection uses "%s".',
                implode(', ', self::ENGINES),
                $engine
            ));
        }

        $prefix = (string) $connection->getTablePrefix();
        $schema = $connection->getSchemaBuilder();
        $excluded = self::excludedTables();
        $tables = [];

        // Ask for the current database only: on MySQL and MariaDB, Laravel
        // lists the tables of every database the user can see when no schema
        // is given.
        foreach ($schema->getTables($schema->getCurrentSchemaListing()) as $table) {
            $name = self::withoutPrefix((string) $table['name'], $prefix);

            if (in_array($name, $excluded, true)) {
                continue;
            }

            // getColumns() and the other readers add the prefix themselves.
            $tables[] = self::describeTable(
                $engine,
                $name,
                $schema->getColumns($name),
                $schema->getIndexes($name),
                $schema->getForeignKeys($name),
                $prefix
            );
        }

        usort($tables, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return ['format' => self::FORMAT, 'tables' => $tables];
    }

    /**
     * Describe one table from the raw rows Laravel's schema inspection returns.
     * This is the pure part of {@see self::describe()}: it needs no connection,
     * so each engine's rows can be fed to it in a unit test.
     *
     * @param  list<array<string, mixed>>  $columns  rows of Schema::getColumns()
     * @param  list<array<string, mixed>>  $indexes  rows of Schema::getIndexes()
     * @param  list<array<string, mixed>>  $foreignKeys  rows of Schema::getForeignKeys()
     * @return array{name: string, columns: list<array<string, mixed>>, primary_key: list<string>, unique: list<list<string>>, indexes: list<list<string>>, foreign_keys: list<array<string, mixed>>}
     */
    public static function describeTable(string $engine, string $name, array $columns, array $indexes, array $foreignKeys, string $prefix = ''): array
    {
        $described = [];

        foreach ($columns as $column) {
            $column = (array) $column;
            $family = self::typeFamily($engine, (string) ($column['type'] ?? $column['type_name'] ?? ''));

            $described[] = [
                'name' => (string) $column['name'],
                'type' => $family,
                'nullable' => (bool) $column['nullable'],
                'default' => self::normalizeDefault($column['default'] ?? null, $family),
            ];
        }

        usort($described, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        // Foreign keys, and the names of the indexes MySQL and MariaDB add for them.
        $foreign = [];
        $implicitIndexes = [];

        foreach ($foreignKeys as $key) {
            $key = (array) $key;
            $keyColumns = self::strings($key['columns'] ?? []);

            $foreign[] = [
                'columns' => $keyColumns,
                'references' => [
                    'table' => self::withoutPrefix((string) ($key['foreign_table'] ?? ''), $prefix),
                    'columns' => self::strings($key['foreign_columns'] ?? []),
                ],
                'on_delete' => self::deleteRule((string) ($key['on_delete'] ?? '')),
            ];

            if ($engine !== 'sqlite' && is_string($key['name'] ?? null) && $key['name'] !== '') {
                $implicitIndexes[strtolower($key['name'])] = $keyColumns;
            }
        }

        $primary = [];
        $unique = [];
        $plain = [];

        foreach ($indexes as $index) {
            $index = (array) $index;
            $indexColumns = self::strings($index['columns'] ?? []);

            if ($indexColumns === []) {
                continue;
            }

            if (! empty($index['primary'])) {
                $primary = $primary === [] ? $indexColumns : $primary;

                continue;
            }

            if (! empty($index['unique'])) {
                $unique[] = $indexColumns;

                continue;
            }

            $indexName = strtolower((string) ($index['name'] ?? ''));

            if (isset($implicitIndexes[$indexName]) && $implicitIndexes[$indexName] === $indexColumns) {
                continue;
            }

            $plain[] = $indexColumns;
        }

        return [
            'name' => $name,
            'columns' => $described,
            'primary_key' => $primary,
            'unique' => self::sortedLists($unique),
            'indexes' => self::sortedLists($plain),
            'foreign_keys' => self::sortedLists($foreign),
        ];
    }

    /**
     * Canonical JSON of a description: what the hash is taken over.
     *
     * @param  array<string, mixed>  $description
     */
    public static function canonicalJson(array $description): string
    {
        return json_encode($description, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * The SHA-256 fingerprint of a description, as 64 lower-case hex digits.
     *
     * @param  array<string, mixed>  $description
     */
    public static function hash(array $description): string
    {
        return hash('sha256', self::canonicalJson($description));
    }

    /** The fingerprint of the live schema. */
    public static function compute(Connection $connection): string
    {
        return self::hash(self::describe($connection));
    }

    /**
     * Record the live fingerprint in the fingerprint table, one new row each
     * time. Returns the fingerprint, or null when the table does not exist.
     */
    public static function record(Connection $connection, ?string $appVersion = null): ?string
    {
        if (! $connection->getSchemaBuilder()->hasTable(self::TABLE)) {
            return null;
        }

        $fingerprint = self::compute($connection);

        $connection->table(self::TABLE)->insert([
            'fingerprint' => $fingerprint,
            'recorded_at' => Clock::utc(),
            'app_version' => $appVersion,
        ]);

        return $fingerprint;
    }

    /**
     * The text of the expected-fingerprint file: the hash and the full
     * description, so a mismatch can be diffed. Indented with two spaces, as
     * .editorconfig asks for JSON files, and ending in a newline.
     *
     * @param  array<string, mixed>  $description
     */
    public static function fileContents(array $description): string
    {
        $json = json_encode(
            ['fingerprint' => self::hash($description), 'description' => $description],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        // PHP indents with four spaces; indentation is the only thing that
        // starts a line with spaces in its output.
        $json = (string) preg_replace_callback(
            '/^ +/m',
            static fn (array $match): string => str_repeat(' ', intdiv(strlen($match[0]), 2)),
            $json
        );

        return $json."\n";
    }

    /**
     * Read the text of an expected-fingerprint file.
     *
     * @return array{fingerprint: string, description: array<string, mixed>}
     *
     * @throws InvalidArgumentException when the text is not a valid file, or its
     *                                  hash does not match its description
     */
    public static function parseFile(string $contents): array
    {
        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('it is not valid JSON ('.$e->getMessage().')', 0, $e);
        }

        if (! is_array($data)
            || ! is_string($data['fingerprint'] ?? null)
            || preg_match('/^[0-9a-f]{64}$/', $data['fingerprint']) !== 1
            || ! is_array($data['description'] ?? null)
            || ! is_array($data['description']['tables'] ?? null)) {
            throw new InvalidArgumentException('it does not have a 64-digit "fingerprint" and a "description" with "tables"');
        }

        if (self::hash($data['description']) !== $data['fingerprint']) {
            throw new InvalidArgumentException('its "fingerprint" does not match its "description", so it was edited by hand');
        }

        return ['fingerprint' => $data['fingerprint'], 'description' => $data['description']];
    }

    /**
     * The type family of a native column type, for one engine.
     *
     * @param  string  $engine  sqlite, mysql or mariadb. The rules are the same for all
     *                          three today; the argument keeps room for an engine-specific
     *                          rule without changing every caller.
     * @param  string  $nativeType  the type as the engine reports it, for example
     *                              "bigint unsigned", "varchar(255)" or "tinyint(1)"
     */
    public static function typeFamily(string $engine, string $nativeType): string
    {
        $type = strtolower(trim($nativeType));

        // The engines declare a boolean as tinyint(1); a wider tinyint is a number.
        if (preg_match('/^tinyint\s*\(\s*1\s*\)/', $type) === 1) {
            return 'boolean';
        }

        $base = (string) preg_replace('/\(.*$/s', '', $type);
        $base = (string) preg_replace('/\s+(unsigned|signed|zerofill)\b.*$/', '', $base);
        $base = trim((string) preg_replace('/\s+/', ' ', $base));

        return self::TYPE_FAMILIES[$base] ?? 'other:'.$base;
    }

    /**
     * A column default in the form shared by all engines, or null for none.
     *
     * @param  mixed  $default  the "default" value of a Schema::getColumns() row
     * @param  string  $family  the column's type family
     */
    public static function normalizeDefault(mixed $default, string $family): ?string
    {
        if ($default === null) {
            return null;
        }

        $value = trim((string) $default);
        $quoted = false;

        if (strlen($value) >= 2 && $value[0] === "'" && $value[-1] === "'") {
            $value = str_replace("''", "'", substr($value, 1, -1));
            $quoted = true;
        }

        // MariaDB reports a column that has DEFAULT NULL as the unquoted text NULL.
        if (! $quoted && strcasecmp($value, 'null') === 0) {
            return null;
        }

        if ($family === 'boolean') {
            return match (strtolower($value)) {
                '1', 'true', "b'1'" => '1',
                '0', 'false', "b'0'" => '0',
                default => $value,
            };
        }

        if (in_array($family, ['integer', 'decimal', 'float'], true)
            && preg_match('/^[+-]?\d+(\.\d+)?$/', $value) === 1) {
            return self::canonicalNumber($value);
        }

        if (! $quoted && in_array($family, ['date', 'time', 'datetime'], true)) {
            $expression = strtolower(self::withoutOuterParentheses($value));

            if (preg_match('/^(current_timestamp|now|localtime|localtimestamp)\s*(\(\s*\d*\s*\))?$/', $expression) === 1) {
                return 'CURRENT_TIMESTAMP';
            }

            if (preg_match('/^(current_date|curdate)\s*(\(\s*\))?$/', $expression) === 1) {
                return 'CURRENT_DATE';
            }

            if (preg_match('/^(current_time|curtime)\s*(\(\s*\d*\s*\))?$/', $expression) === 1) {
                return 'CURRENT_TIME';
            }
        }

        return $value;
    }

    /**
     * The on-delete rule in the form shared by all engines.
     */
    public static function deleteRule(string $rule): string
    {
        $rule = strtolower(trim($rule));

        return in_array($rule, ['', 'no action', 'restrict'], true) ? 'restrict' : $rule;
    }

    /**
     * Tables left out of every description: Laravel's migration log, which
     * differs between installs, and the fingerprint table itself.
     *
     * @return list<string>
     */
    public static function excludedTables(): array
    {
        $migrations = config('database.migrations', 'migrations');
        $log = is_array($migrations) ? ($migrations['table'] ?? 'migrations') : $migrations;

        return [(string) $log, self::TABLE];
    }

    /**
     * Compare two descriptions and list what differs, one line per change. A
     * line starts with "-" for something the expected schema has and the actual
     * one lacks, "+" for something the actual schema has and the expected one
     * lacks, and "~" for something that changed.
     *
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $actual
     * @return list<string>
     */
    public static function diff(array $expected, array $actual): array
    {
        $lines = [];
        $before = self::byName($expected['tables'] ?? []);
        $after = self::byName($actual['tables'] ?? []);
        $names = array_unique(array_merge(array_keys($before), array_keys($after)));
        usort($names, static fn (string $a, string $b): int => strcmp($a, $b));

        foreach ($names as $name) {
            if (! isset($after[$name])) {
                $lines[] = "- table {$name}: expected, but not in the database";

                continue;
            }

            if (! isset($before[$name])) {
                $lines[] = "+ table {$name}: in the database, but not expected";

                continue;
            }

            array_push($lines, ...self::diffTable($name, $before[$name], $after[$name]));
        }

        if (($expected['format'] ?? null) !== ($actual['format'] ?? null)) {
            array_unshift($lines, sprintf(
                '~ description format: expected %s, built %s',
                json_encode($expected['format'] ?? null),
                json_encode($actual['format'] ?? null)
            ));
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    private static function diffTable(string $table, array $before, array $after): array
    {
        $lines = [];

        // Columns
        $oldColumns = self::byName($before['columns'] ?? []);
        $newColumns = self::byName($after['columns'] ?? []);
        $names = array_unique(array_merge(array_keys($oldColumns), array_keys($newColumns)));
        usort($names, static fn (string $a, string $b): int => strcmp($a, $b));

        foreach ($names as $name) {
            if (! isset($newColumns[$name])) {
                $lines[] = "- column {$table}.{$name}: expected (".self::columnText($oldColumns[$name]).'), but not in the database';
            } elseif (! isset($oldColumns[$name])) {
                $lines[] = "+ column {$table}.{$name}: in the database (".self::columnText($newColumns[$name]).'), but not expected';
            } else {
                $changes = [];

                if ($oldColumns[$name]['type'] !== $newColumns[$name]['type']) {
                    $changes[] = "type {$oldColumns[$name]['type']} -> {$newColumns[$name]['type']}";
                }

                if ($oldColumns[$name]['nullable'] !== $newColumns[$name]['nullable']) {
                    $changes[] = ($oldColumns[$name]['nullable'] ? 'null' : 'not null').' -> '.($newColumns[$name]['nullable'] ? 'null' : 'not null');
                }

                if ($oldColumns[$name]['default'] !== $newColumns[$name]['default']) {
                    $changes[] = 'default '.self::defaultText($oldColumns[$name]['default']).' -> '.self::defaultText($newColumns[$name]['default']);
                }

                if ($changes !== []) {
                    $lines[] = "~ column {$table}.{$name}: ".implode('; ', $changes);
                }
            }
        }

        // Primary key
        if (($before['primary_key'] ?? []) !== ($after['primary_key'] ?? [])) {
            $lines[] = sprintf(
                '~ primary key of %s: %s -> %s',
                $table,
                self::columnList($before['primary_key'] ?? []),
                self::columnList($after['primary_key'] ?? [])
            );
        }

        // Unique and plain indexes
        foreach (['unique' => 'unique index', 'indexes' => 'index'] as $key => $label) {
            $old = self::keyed($before[$key] ?? []);
            $new = self::keyed($after[$key] ?? []);

            foreach (array_diff_key($old, $new) as $columns) {
                $lines[] = "- {$label} on {$table}".self::columnList($columns).': expected, but not in the database';
            }

            foreach (array_diff_key($new, $old) as $columns) {
                $lines[] = "+ {$label} on {$table}".self::columnList($columns).': in the database, but not expected';
            }
        }

        // Foreign keys: the same columns and target is the same key; a changed
        // on-delete rule is a change to it.
        $old = self::foreignKeysByTarget($before['foreign_keys'] ?? []);
        $new = self::foreignKeysByTarget($after['foreign_keys'] ?? []);

        foreach (array_diff_key($old, $new) as $key) {
            $lines[] = "- foreign key on {$table} ".self::foreignKeyText($key).': expected, but not in the database';
        }

        foreach (array_diff_key($new, $old) as $key) {
            $lines[] = "+ foreign key on {$table} ".self::foreignKeyText($key).': in the database, but not expected';
        }

        foreach (array_intersect_key($old, $new) as $id => $key) {
            if ($key['on_delete'] !== $new[$id]['on_delete']) {
                $lines[] = "~ foreign key on {$table} ".self::foreignKeyText($key).": on delete {$key['on_delete']} -> {$new[$id]['on_delete']}";
            }
        }

        return $lines;
    }

    /** @param array<string, mixed> $column */
    private static function columnText(array $column): string
    {
        return sprintf(
            '%s, %s, default %s',
            $column['type'],
            $column['nullable'] ? 'null' : 'not null',
            self::defaultText($column['default'])
        );
    }

    private static function defaultText(?string $default): string
    {
        return $default === null ? 'none' : "'{$default}'";
    }

    /** @param list<string> $columns */
    private static function columnList(array $columns): string
    {
        return '('.implode(', ', $columns).')';
    }

    /** @param array<string, mixed> $key */
    private static function foreignKeyText(array $key): string
    {
        return sprintf(
            '%s -> %s%s',
            self::columnList($key['columns']),
            $key['references']['table'],
            self::columnList($key['references']['columns'])
        );
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, array<string, mixed>>
     */
    private static function byName(array $items): array
    {
        $byName = [];

        foreach ($items as $item) {
            $byName[(string) $item['name']] = $item;
        }

        return $byName;
    }

    /**
     * @param  list<list<string>>  $lists
     * @return array<string, list<string>>
     */
    private static function keyed(array $lists): array
    {
        $keyed = [];

        foreach ($lists as $list) {
            $keyed[self::canonicalJson($list)] = $list;
        }

        return $keyed;
    }

    /**
     * @param  list<array<string, mixed>>  $keys
     * @return array<string, array<string, mixed>>
     */
    private static function foreignKeysByTarget(array $keys): array
    {
        $byTarget = [];

        foreach ($keys as $key) {
            $byTarget[self::canonicalJson([$key['columns'], $key['references']])] = $key;
        }

        return $byTarget;
    }

    /**
     * Sort lists of columns (or foreign key arrays) by their JSON text and drop
     * repeats, so the order the engine returns them in does not matter.
     *
     * @param  list<array<mixed>>  $items
     * @return list<array<mixed>>
     */
    private static function sortedLists(array $items): array
    {
        $keyed = [];

        foreach ($items as $item) {
            $keyed[self::canonicalJson($item)] = $item;
        }

        uksort($keyed, static fn (string $a, string $b): int => strcmp($a, $b));

        return array_values($keyed);
    }

    /**
     * @param  iterable<mixed>  $values
     * @return list<string>
     */
    private static function strings(iterable $values): array
    {
        $strings = [];

        foreach ($values as $value) {
            $strings[] = (string) $value;
        }

        return $strings;
    }

    private static function withoutPrefix(string $name, string $prefix): string
    {
        return $prefix !== '' && str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name;
    }

    /** "(CURDATE())" becomes "CURDATE()": strip parentheses that wrap the whole expression. */
    private static function withoutOuterParentheses(string $expression): string
    {
        $expression = trim($expression);

        while (str_starts_with($expression, '(') && str_ends_with($expression, ')')) {
            $depth = 0;

            foreach (str_split($expression) as $position => $character) {
                $depth += $character === '(' ? 1 : ($character === ')' ? -1 : 0);

                // The first bracket closes before the end: they do not wrap the whole.
                if ($depth === 0 && $position < strlen($expression) - 1) {
                    return $expression;
                }
            }

            $expression = trim(substr($expression, 1, -1));
        }

        return $expression;
    }

    /** Write a plain decimal number without a plus sign or trailing zeros. */
    private static function canonicalNumber(string $number): string
    {
        $number = ltrim($number, '+');

        if (str_contains($number, '.')) {
            $number = rtrim(rtrim($number, '0'), '.');
        }

        return in_array($number, ['', '-', '-0'], true) ? '0' : $number;
    }
}
