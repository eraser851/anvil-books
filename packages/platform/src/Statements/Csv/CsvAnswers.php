<?php

namespace Anvil\Platform\Statements\Csv;

use InvalidArgumentException;

/**
 * Which column of a CSV file holds what, and how its dates and amounts are
 * written: the reader's guess, or what a person answered. Columns are named by
 * the file's headings ("Column 1", "Column 2"... in a file with none).
 *
 * A guess may lack the date's format or the decimal mark, where the file could
 * be read two ways, and the date, description or amount columns where none was
 * found. Answers given to the reader must be complete (isComplete()).
 *
 * toArray() and fromArray() are for an application that keeps the answers. They
 * hold the headings and are used only for a file with the same ones.
 */
final readonly class CsvAnswers
{
    /**
     * @param  list<string>  $headings  the file's headings, in order
     * @param  bool  $hasHeadings  false when the file names no columns
     * @param  string|null  $amount  the one amount column, or null when money out and money in stand apart
     * @param  string|null  $out  the money out column, with $in
     * @param  string|null  $decimalMark  "." or ","
     *
     * @throws InvalidArgumentException a column that is not among the headings, or a decimal mark that is neither
     */
    public function __construct(
        public array $headings,
        public bool $hasHeadings,
        public ?string $date,
        public ?DateFormat $dateFormat,
        public ?string $description,
        public ?string $amount,
        public ?string $out,
        public ?string $in,
        public ?string $decimalMark,
        public ?string $memo = null,
        public ?string $checkNumber = null,
        public ?string $balance = null,
    ) {
        foreach ([$date, $description, $amount, $out, $in, $memo, $checkNumber, $balance] as $column) {
            if ($column !== null && ! in_array($column, $headings, true)) {
                throw new InvalidArgumentException('An answer names a column the file does not have.');
            }
        }

        if (! in_array($decimalMark, [null, '.', ','], true)) {
            throw new InvalidArgumentException('The decimal mark must be "." or ",".');
        }

        if ($amount !== null && ($out !== null || $in !== null)) {
            throw new InvalidArgumentException('Amounts stand in one column, or in two: money out and money in.');
        }
    }

    /** Whether lines can be read by these answers. */
    public function isComplete(): bool
    {
        return $this->date !== null && $this->dateFormat !== null && $this->description !== null && $this->decimalMark !== null
            && ($this->amount !== null || ($this->out !== null && $this->in !== null));
    }

    /**
     * Whether these answers are for a file with these headings: the same names
     * in the same order, upper and lower case and runs of spaces aside.
     *
     * @param  list<string>  $headings
     */
    public function fits(array $headings, bool $hasHeadings): bool
    {
        return $hasHeadings === $this->hasHeadings && array_map(self::even(...), $headings) === array_map(self::even(...), $this->headings);
    }

    /**
     * The same answers under the headings as this file writes them.
     *
     * @param  list<string>  $headings
     */
    public function under(array $headings): self
    {
        $name = fn (?string $column): ?string => $column === null ? null : $headings[(int) array_search($column, $this->headings, true)];

        return new self($headings, $this->hasHeadings, $name($this->date), $this->dateFormat, $name($this->description), $name($this->amount), $name($this->out), $name($this->in), $this->decimalMark, $name($this->memo), $name($this->checkNumber), $name($this->balance));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'headings' => $this->headings,
            'has_headings' => $this->hasHeadings,
            'date' => $this->date,
            'date_format' => $this->dateFormat?->value,
            'description' => $this->description,
            'amount' => $this->amount,
            'out' => $this->out,
            'in' => $this->in,
            'decimal_mark' => $this->decimalMark,
            'memo' => $this->memo,
            'check_number' => $this->checkNumber,
            'balance' => $this->balance,
        ];
    }

    /**
     * @param  array<string, mixed>  $data  what toArray() gave
     *
     * @throws InvalidArgumentException it is not that
     */
    public static function fromArray(array $data): self
    {
        $headings = $data['headings'] ?? null;

        if (! is_array($headings) || array_filter($headings, is_string(...)) !== $headings) {
            throw new InvalidArgumentException('The answers have no headings.');
        }

        $text = static function (string $key) use ($data): ?string {
            $value = $data[$key] ?? null;

            return $value === null || is_string($value) ? $value : throw new InvalidArgumentException("The answer \"{$key}\" is not a text.");
        };
        $format = $text('date_format');

        return new self(
            array_values($headings),
            (bool) ($data['has_headings'] ?? true),
            $text('date'),
            $format === null ? null : (DateFormat::tryFrom($format) ?? throw new InvalidArgumentException('The answers name no date format that is read.')),
            $text('description'),
            $text('amount'),
            $text('out'),
            $text('in'),
            $text('decimal_mark'),
            $text('memo'),
            $text('check_number'),
            $text('balance'),
        );
    }

    /** A heading as headings are compared: spaces evened out, ASCII letters in lower case. */
    private static function even(string $heading): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', $heading)));
    }
}
