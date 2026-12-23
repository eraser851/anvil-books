<?php

namespace Anvil\Platform\Statements\Csv;

/** How a CSV file's columns were taken, for the page where a person checks or answers them. */
final readonly class CsvReading
{
    /** `asks`: no column of dates was found. */
    public const DATE_COLUMN = 'date_column';

    /** `asks`: no column of words was found. */
    public const DESCRIPTION_COLUMN = 'description_column';

    /** `asks`: no column of amounts was found, or the file has no headings and several columns could be it. */
    public const AMOUNT_COLUMN = 'amount_column';

    /** `asks`: every date reads both month first and day first. `dateFormats` holds the two. */
    public const DATE_ORDER = 'date_order';

    /** `asks`: the only separators in the amounts have three digits after them ("1,234"), so either could be the decimal mark. */
    public const DECIMAL_MARK = 'decimal_mark';

    /**
     * @param  string  $delimiter  ",", ";", a tab or "|"
     * @param  int|null  $headingLine  the file's line with the headings, or null when it has none
     * @param  int  $linesAbove  how many lines above the headings hold something (an account's name, a period); they are not read
     * @param  array<int, list<string>>  $firstRows  the first five rows below the headings as the file has them, by the file's line number
     * @param  CsvAnswers  $columns  what the lines were read by, or, while something is asked, the guess so far
     * @param  bool  $answered  whether `columns` are the answers given to the reader, and not its guess
     * @param  list<string>  $asks  what must be answered before the lines are read, as the constants above
     * @param  list<DateFormat>  $dateFormats  the formats that read the most of the date column
     * @param  string|null  $dateProof  a date of the file that only the chosen order of day and month can read
     */
    public function __construct(
        public string $delimiter,
        public ?int $headingLine,
        public int $linesAbove,
        public array $firstRows,
        public CsvAnswers $columns,
        public bool $answered,
        public array $asks = [],
        public array $dateFormats = [],
        public ?string $dateProof = null,
    ) {}
}
