<?php

namespace Anvil\Platform\Transfer;

use JsonException;

/**
 * One row of a table as one line of a .jsonl file, and back.
 *
 * A line is a JSON object with the table's columns in the manifest's order. A
 * value is a string, exactly as the database holds it, or null. Numbers are
 * not JSON numbers: a decimal such as "1.50", a code such as "0012" and a date
 * never pass through a floating-point number, so nothing is rounded, trimmed
 * or re-formatted on the way. The one exception is a value the database driver
 * itself hands over as a PHP float (SQLite does that for a decimal column, and
 * the engines do it for float and double columns); it is written with enough
 * digits to read back as the same float.
 *
 * A column that holds bytes (a blob) is written as base64, because bytes that
 * are not valid text cannot be put into JSON as they are. Text that is not
 * valid UTF-8 is refused instead of being changed.
 */
final class RowCodec
{
    /** One row may take up to this many bytes. A longer line is not ours. */
    public const MAX_LINE_BYTES = 16777216;

    /**
     * @param  list<string>  $columns  the order of the values in a row
     * @param  list<string>  $binaryColumns  the columns written as base64
     */
    public function __construct(
        private readonly string $table,
        private readonly array $columns,
        private readonly array $binaryColumns = [],
    ) {}

    /**
     * The line for one row, without its line break.
     *
     * @param  array<string, mixed>  $row  column => the value as the database driver returned it
     *
     * @throws TransferException a text column holds bytes that are not valid UTF-8
     */
    public function encode(array $row): string
    {
        $values = [];

        foreach ($this->columns as $column) {
            $text = self::text($row[$column] ?? null);

            if ($text !== null) {
                if (in_array($column, $this->binaryColumns, true)) {
                    $text = base64_encode($text);
                } elseif (! mb_check_encoding($text, 'UTF-8')) {
                    throw new TransferException('The column "'.$column.'" in the table "'.$this->table.'" holds bytes that are not valid text, so the table cannot be written to an export.');
                }
            }

            $values[$column] = $text;
        }

        // An object, so a column named "0" or "1" cannot turn the row into a list.
        return json_encode((object) $values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * The row for one line, with each binary column turned back into bytes.
     *
     * @return array<string, string|null> column => value
     *
     * @throws TransferException the line is not a row of this table
     */
    public function decode(string $line, int $number): array
    {
        try {
            $data = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->damaged($number, 'is not valid JSON');
        }

        if (! is_array($data) || array_map('strval', array_keys($data)) !== $this->columns) {
            throw $this->damaged($number, 'does not hold the columns the manifest lists, in the same order');
        }

        $row = [];

        foreach (array_values($data) as $position => $value) {
            $column = $this->columns[$position];

            if ($value !== null && ! is_string($value)) {
                throw $this->damaged($number, 'has a value that is not text');
            }

            if ($value !== null && in_array($column, $this->binaryColumns, true)) {
                $value = base64_decode($value, true);

                if ($value === false) {
                    throw $this->damaged($number, 'has binary data that is not valid base64');
                }
            }

            $row[$column] = $value;
        }

        return $row;
    }

    /**
     * A value as the database driver returned it, as the text that goes into an
     * export. Strings are kept as they are. A whole number is written in
     * digits. A float is written with enough digits to read back as the same
     * float.
     */
    public static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_string($value) => $value,
            is_int($value) => (string) $value,
            is_float($value) => var_export($value, true),
            is_bool($value) => $value ? '1' : '0',
            default => throw new TransferException('The database returned a value of a kind that an export cannot hold.'),
        };
    }

    private function damaged(int $number, string $problem): TransferException
    {
        return new TransferException('Row '.$number.' of the table "'.$this->table.'" '.$problem.', so the export is damaged. Nothing was imported.');
    }
}
