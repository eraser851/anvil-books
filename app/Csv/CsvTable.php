<?php

namespace App\Csv;

/**
 * A CSV file whose first row names its columns, read into rows of named
 * cells. The importers say which columns they know, each by the names a file
 * may give it (case and spaces do not matter), and which they need; a column
 * the file names that nobody knows is left out.
 */
final readonly class CsvTable
{
    /**
     * @param  array<int, array<string, string>>  $rows  by row number (the header is row 1 or later): column key => cell
     * @param  list<string>  $columns  the known columns the file has
     */
    private function __construct(
        public array $rows,
        public array $columns,
    ) {}

    /**
     * @param  array<string, list<string>>  $known  column key => the names a file may give it
     * @param  list<string>  $required  the keys that must be there
     *
     * @throws CsvException the file is empty, not text, or lacks a column it needs
     */
    public static function read(string $bytes, array $known, array $required): self
    {
        $rows = (new CsvReader)->read($bytes);
        $headerRow = array_key_first($rows);
        $header = $rows[$headerRow];
        unset($rows[$headerRow]);

        $index = [];

        foreach ($header as $position => $name) {
            $name = self::normal($name);

            foreach ($known as $key => $names) {
                if (! isset($index[$key]) && in_array($name, array_map(self::normal(...), $names), true)) {
                    $index[$key] = $position;
                }
            }
        }

        $missing = array_values(array_diff($required, array_keys($index)));

        if ($missing !== []) {
            throw new CsvException(sprintf(
                'The first row must name the columns; %s missing. The columns are: %s.',
                count($missing) === 1 ? "\"{$missing[0]}\" is" : '"'.implode('", "', $missing).'" are',
                implode(', ', array_keys($known)),
            ));
        }

        $named = [];

        foreach ($rows as $number => $cells) {
            foreach ($index as $key => $position) {
                $named[$number][$key] = $cells[$position] ?? '';
            }
        }

        return new self($named, array_keys($index));
    }

    private static function normal(string $name): string
    {
        return (string) preg_replace('/[\s_\-]+/', ' ', mb_strtolower(trim($name)));
    }
}
