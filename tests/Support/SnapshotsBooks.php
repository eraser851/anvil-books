<?php

namespace Tests\Support;

use Anvil\Core\Money;
use BackedEnum;
use DateTimeInterface;
use FilesystemIterator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Everything an install keeps, to compare before and after: every row of every
 * table, every file of the data folder, and a reading as plain values.
 */
trait SnapshotsBooks
{
    /** @return array<string, list<string>> each table's columns, in order */
    protected function columns(): array
    {
        $columns = [];

        foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $table) {
            $columns[$table['name']] = Schema::getColumnListing($table['name']);
        }

        ksort($columns);

        return $columns;
    }

    /** @return array<string, list<array<string, mixed>>> every row of every table, by its key */
    protected function everyRow(): array
    {
        $rows = [];

        foreach ($this->columns() as $table => $columns) {
            $query = DB::table($table);

            foreach (collect(Schema::getIndexes($table))->firstWhere('primary', true)['columns'] ?? $columns as $column) {
                $query->orderBy($column);
            }

            $rows[$table] = $query->get()->map(static fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    /** @return array<string, string> each file of the data folder, logs left out => its SHA-256 */
    protected function filesKept(): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dataDirectory(), FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($this->dataDirectory()) + 1));

            if ($file->isFile() && ! str_ends_with($name, '.log')) {
                $files[$name] = (string) hash_file('sha256', $file->getPathname());
            }
        }

        ksort($files);

        return $files;
    }

    /** A reading as plain values, a row it names by its id (the rows are compared on their own). */
    protected static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Money => $value->minor(),
            $value instanceof Model => [$value::class, $value->getKey()],
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format('c'),
            is_iterable($value) => array_map(self::plain(...), is_array($value) ? $value : iterator_to_array($value)),
            is_object($value) => array_map(self::plain(...), get_object_vars($value)),
            default => $value,
        };
    }
}
