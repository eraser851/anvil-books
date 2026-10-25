<?php

namespace Anvil\Platform\Transfer;

use Anvil\Core\SchemaFingerprint;

/**
 * What an export and an import need to know about one table, read from the
 * live schema and from nothing else, so any table a migration adds is handled
 * without a line of code about it.
 *
 *  - columns: the columns whose values are exported, in the order the table
 *    declares them. A generated column is left out: the database works it out
 *    again, and refuses a value written into it.
 *  - binaryColumns: the columns that hold bytes rather than text (blob and
 *    friends). Their values are written as base64, because bytes that are not
 *    valid text cannot be written into JSON as they are.
 *  - primaryKey: the columns the rows are put in order by. A table with no
 *    primary key is put in order by all its columns.
 *  - dependsOn: the other tables that its foreign keys point to. Their rows
 *    have to be inserted first.
 *  - selfReferences: foreign keys that point back at the same table (a parent
 *    account, say). Rows within the table have to be inserted parent first.
 */
final readonly class TableInfo
{
    /**
     * @param  list<string>  $columns
     * @param  list<string>  $binaryColumns
     * @param  list<string>  $primaryKey
     * @param  list<string>  $dependsOn
     * @param  list<array{columns: list<string>, references: list<string>}>  $selfReferences
     */
    public function __construct(
        public string $name,
        public array $columns,
        public array $binaryColumns,
        public array $primaryKey,
        public array $dependsOn,
        public array $selfReferences,
    ) {}

    /**
     * Build the description from the raw rows Laravel's schema inspection
     * returns (Schema::getColumns(), getIndexes() and getForeignKeys()). This is
     * the pure part of reading a table, so it can be tested with hand-written rows.
     *
     * @param  list<array<string, mixed>>  $columns
     * @param  list<array<string, mixed>>  $indexes
     * @param  list<array<string, mixed>>  $foreignKeys
     */
    public static function fromSchema(string $engine, string $name, array $columns, array $indexes, array $foreignKeys, string $prefix = ''): self
    {
        $exported = [];
        $binary = [];

        foreach ($columns as $column) {
            $column = (array) $column;

            if (! empty($column['generation'])) {
                continue;
            }

            $exported[] = (string) $column['name'];

            $family = SchemaFingerprint::typeFamily($engine, (string) ($column['type'] ?? $column['type_name'] ?? ''));

            if (in_array($family, ['binary', 'geometry'], true)) {
                $binary[] = (string) $column['name'];
            }
        }

        $primary = [];

        foreach ($indexes as $index) {
            $index = (array) $index;

            if (! empty($index['primary'])) {
                $primary = array_map('strval', (array) ($index['columns'] ?? []));

                break;
            }
        }

        $dependsOn = [];
        $self = [];

        foreach ($foreignKeys as $key) {
            $key = (array) $key;
            $target = (string) ($key['foreign_table'] ?? '');

            if ($prefix !== '' && str_starts_with($target, $prefix)) {
                $target = substr($target, strlen($prefix));
            }

            if ($target === $name) {
                $self[] = [
                    'columns' => array_map('strval', (array) ($key['columns'] ?? [])),
                    'references' => array_map('strval', (array) ($key['foreign_columns'] ?? [])),
                ];
            } elseif ($target !== '' && ! in_array($target, $dependsOn, true)) {
                $dependsOn[] = $target;
            }
        }

        sort($dependsOn, SORT_STRING);

        return new self($name, $exported, $binary, $primary, $dependsOn, $self);
    }

    /**
     * The columns the rows are put in order by: the primary key, or every column
     * when there is none, so the order is the same every time.
     *
     * @return list<string>
     */
    public function orderBy(): array
    {
        return $this->primaryKey !== [] ? $this->primaryKey : $this->columns;
    }
}
