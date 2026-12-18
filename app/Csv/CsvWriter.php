<?php

namespace App\Csv;

use Anvil\Core\Money;

/**
 * Writes a CSV file the way spreadsheets read it, by the conventions Anvil
 * Keep's exports already keep: UTF-8 with a byte-order mark, CRLF line ends,
 * and RFC 4180 quoting (a cell is quoted when it holds a comma, a quote or a
 * line break, or starts or ends with a space).
 *
 * Guarded against spreadsheet formulas: a text cell that begins with =, +, -,
 *
 * @, a tab or a carriage return gets an apostrophe in front, so a spreadsheet
 * shows it as text and never runs it (CsvReader takes the apostrophe off
 * again). Amounts are not text: a Money cell is written as a plain decimal
 * ("-1284.57"; no symbol, no thousands separators), and its minus stays a
 * number. Whole numbers (line numbers) are written as they are.
 */
final class CsvWriter
{
    public const BOM = "\xEF\xBB\xBF";

    /** The characters a spreadsheet takes as the start of a formula. */
    public const FORMULA_STARTS = ['=', '+', '-', '@', "\t", "\r"];

    /** @var list<string> */
    private array $lines = [];

    /** @param list<string> $header */
    public function __construct(array $header)
    {
        $this->lines[] = implode(',', array_map(self::text(...), $header));
    }

    /**
     * Add a row: text (made formula-safe), an amount, a whole number, or
     * nothing (an empty cell).
     *
     * @param  list<string|Money|int|null>  $cells
     */
    public function row(array $cells): self
    {
        $this->lines[] = implode(',', array_map(static fn (string|Money|int|null $cell): string => match (true) {
            $cell instanceof Money => $cell->toPlainString(),
            is_int($cell) => (string) $cell,
            default => self::text($cell),
        }, $cells));

        return $this;
    }

    /** How many rows were added after the header. */
    public function count(): int
    {
        return count($this->lines) - 1;
    }

    public function contents(): string
    {
        return self::BOM.implode("\r\n", $this->lines)."\r\n";
    }

    /** A text cell, formula-safe and quoted when it must be. */
    public static function text(?string $value): string
    {
        $value ??= '';

        if ($value !== '' && in_array($value[0], self::FORMULA_STARTS, true)) {
            $value = "'".$value;
        }

        return preg_match('/[",\r\n]/', $value) === 1 || ($value !== '' && ($value[0] === ' ' || str_ends_with($value, ' ')))
            ? '"'.str_replace('"', '""', $value).'"'
            : $value;
    }
}
