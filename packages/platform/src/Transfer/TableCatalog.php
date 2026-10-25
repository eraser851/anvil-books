<?php

namespace Anvil\Platform\Transfer;

use Anvil\Core\Product;
use Anvil\Core\SchemaFingerprint;
use Illuminate\Database\Connection;

/**
 * Which tables an export carries, and in what order an import has to fill
 * them. Both come from the live database, never from a list written by hand,
 * so a table that a later migration adds travels without any change here:
 *
 *  - every table of the current database is included, except the ones in
 *    {@see ExportFormat::EXCLUDED_TABLES}, the product's own (excluded_tables in
 *    its product.json, see Product::excludedTables()), Laravel's migrations log
 *    and the schema fingerprint table (see {@see self::exclusions()});
 *  - the tables are put in an order in which a table comes after every table
 *    its foreign keys point to. Tables that do not depend on each other are
 *    in name order, so the order is the same every time. A table that points
 *    at itself is fine (its rows are ordered inside the table, see Importer);
 *    tables that point at each other in a circle have no such order, and are
 *    refused with a message that names them.
 */
final class TableCatalog
{
    /** @param list<TableInfo> $tables in the order an import fills them */
    private function __construct(private readonly array $tables) {}

    /**
     * Read the tables of a connection's current database.
     *
     * @throws TransferException a table has a name an export cannot hold, points at a table that is left out, or is part of a circle of foreign keys; or the connection is not SQLite, MySQL or MariaDB
     */
    public static function read(Connection $connection): self
    {
        $engine = $connection->getDriverName();

        if (! in_array($engine, SchemaFingerprint::ENGINES, true)) {
            throw new TransferException('Export and import work with '.implode(', ', SchemaFingerprint::ENGINES).'. This database is "'.$engine.'".');
        }

        $prefix = (string) $connection->getTablePrefix();
        $schema = $connection->getSchemaBuilder();
        $excluded = self::exclusions();

        $names = [];

        // The current database only: on MySQL and MariaDB, Laravel lists the
        // tables of every database the user can see when no schema is given.
        foreach ($schema->getTables($schema->getCurrentSchemaListing()) as $table) {
            $name = (string) $table['name'];
            $names[] = $prefix !== '' && str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name;
        }

        sort($names, SORT_STRING);

        $tables = [];

        foreach ($names as $name) {
            if (isset($excluded[$name])) {
                continue;
            }

            if (! ExportFormat::isTableName($name)) {
                throw new TransferException('The table "'.$name.'" has a name that an export cannot hold. Table names may use letters, digits and underscores, up to 64 characters.');
            }

            $tables[$name] = TableInfo::fromSchema(
                $engine,
                $name,
                $schema->getColumns($name),
                $schema->getIndexes($name),
                $schema->getForeignKeys($name),
                $prefix
            );
        }

        $dependencies = [];

        foreach ($tables as $name => $info) {
            foreach ($info->dependsOn as $target) {
                // An export without the table it points at could not be imported.
                if (isset($excluded[$target]) && in_array($target, $names, true)) {
                    throw new TransferException('The table "'.$name.'" has a foreign key to the table "'.$target.'", which exports leave out. An export would hold rows that could not be imported again.');
                }
            }

            $dependencies[$name] = array_values(array_filter($info->dependsOn, static fn (string $target): bool => isset($tables[$target])));
        }

        return new self(array_map(static fn (string $name): TableInfo => $tables[$name], self::order($dependencies)));
    }

    /**
     * The tables, each after every table it depends on.
     *
     * @return list<TableInfo>
     */
    public function tables(): array
    {
        return $this->tables;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(static fn (TableInfo $table): string => $table->name, $this->tables);
    }

    /**
     * Every table that is left out, with the reason: the fixed list, the product's
     * own (see Product::excludedTables()), Laravel's
     * migrations log (the manifest records which migrations had run, and the
     * install that imports keeps its own log) and the fingerprint table (each
     * database keeps the history of its own layout).
     *
     * @return array<string, string>
     */
    public static function exclusions(): array
    {
        [$migrations, $fingerprints] = SchemaFingerprint::excludedTables();

        return [
            ...ExportFormat::EXCLUDED_TABLES,
            ...Product::excludedTables(),
            $migrations => 'It is Laravel\'s log of which migrations ran. The manifest records their names, and the install that imports keeps its own log.',
            $fingerprints => 'It is the history of this database\'s layout, and each database keeps its own.',
        ];
    }

    /**
     * The names of the migrations that have run, sorted. An export records them
     * and an import compares them with its own, because two installs whose
     * migrations differ are not the same version even if the layouts agree.
     *
     * @return list<string>
     */
    public static function migrationLog(Connection $connection): array
    {
        $table = SchemaFingerprint::excludedTables()[0];

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return [];
        }

        $names = $connection->table($table)->pluck('migration')->map(static fn (mixed $name): string => (string) $name)->all();
        sort($names, SORT_STRING);

        return array_values($names);
    }

    /**
     * Put tables in an order where each comes after the tables it depends on.
     * Tables that are ready at the same time are in name order. This is the
     * pure part of {@see self::read()}.
     *
     * @param  array<string, list<string>>  $dependencies  table => the tables it depends on (a table never depends on itself)
     * @return list<string>
     *
     * @throws TransferException the tables depend on each other in a circle
     */
    public static function order(array $dependencies): array
    {
        ksort($dependencies, SORT_STRING);

        $ordered = [];
        $remaining = $dependencies;

        while ($remaining !== []) {
            $ready = [];

            foreach ($remaining as $name => $targets) {
                if (array_diff($targets, $ordered) === []) {
                    $ready[] = (string) $name;
                }
            }

            if ($ready === []) {
                throw new TransferException(sprintf(
                    'These tables point at each other through foreign keys in a circle: %s. There is no order in which their rows can be inserted, so they cannot be exported or imported.',
                    implode(', ', self::circle($remaining))
                ));
            }

            foreach ($ready as $name) {
                $ordered[] = $name;
                unset($remaining[$name]);
            }
        }

        return $ordered;
    }

    /**
     * The tables of a circle, without the tables that only wait on it: tables
     * that no other stuck table depends on are dropped until none can be.
     *
     * @param  array<string, list<string>>  $stuck
     * @return list<string>
     */
    private static function circle(array $stuck): array
    {
        do {
            $dropped = false;

            foreach (array_keys($stuck) as $name) {
                $needed = false;

                foreach ($stuck as $other => $targets) {
                    if ($other !== $name && in_array($name, $targets, true)) {
                        $needed = true;

                        break;
                    }
                }

                if (! $needed) {
                    unset($stuck[$name]);
                    $dropped = true;
                }
            }
        } while ($dropped && $stuck !== []);

        $names = array_map('strval', array_keys($stuck));
        sort($names, SORT_STRING);

        return $names;
    }
}
