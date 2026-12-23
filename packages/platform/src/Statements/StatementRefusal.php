<?php

namespace Anvil\Platform\Statements;

use Anvil\Platform\Statements\Csv\CsvReading;

/**
 * Why a file is not read as a statement: a reason (one of the constants), and
 * the facts an application needs to word it. sentence() gives a plain sentence
 * for each reason, naming no product, for an application that wants no words of
 * its own.
 *
 * The sentence never repeats what the file holds, so it can go in a log. The
 * text that could not be read is in `text`, for the page only.
 */
final readonly class StatementRefusal
{
    /** The file has no bytes, or nothing but blank space. */
    public const EMPTY = 'empty';

    /** The file has more bytes than the limit. `limit` holds it. */
    public const TOO_LARGE = 'too_large';

    /** The file has more statement lines than the limit. `limit` holds it. */
    public const TOO_MANY_LINES = 'too_many_lines';

    /** The file has far more cells, or tags, than a statement of any allowed length. */
    public const TOO_COMPLEX = 'too_complex';

    public const PDF = 'pdf';

    /** A web page saved as a statement: mostly a sign-in page the bank sent in place of the file. */
    public const WEB_PAGE = 'web_page';

    /** The bytes are not text. `text` holds FileKind::lookalike()'s name for them, or null. */
    public const NOT_TEXT = 'not_text';

    /** The text is in an encoding that is not read. `text` holds its name, or null when the file names none. */
    public const ENCODING = 'encoding';

    /** The text is neither OFX nor a table with dates and amounts in it. */
    public const NOT_A_STATEMENT = 'not_a_statement';

    /** The bank answered the download with an error instead of a statement. `text` holds its code. */
    public const SIGN_ON_ERROR = 'sign_on_error';

    /** The only statement in the file is one the bank marks as failed. `text` holds its code. */
    public const STATEMENT_FAILED = 'statement_failed';

    public const INVESTMENT_ONLY = 'investment_only';

    /** An OFX file with no bank or card statement in it. */
    public const NO_STATEMENT = 'no_statement';

    /** An OFX statement that does not say which account it is for. */
    public const NO_ACCOUNT_NUMBER = 'no_account_number';

    /** An OFX file whose closing tag is missing, so lines may be missing too. */
    public const CUT_SHORT = 'cut_short';

    /** An OFX file whose tags are broken where a statement line would be lost or read wrongly. */
    public const DAMAGED = 'damaged';

    /** A table with column names and nothing below them. */
    public const NO_LINES = 'no_lines';

    /** A table with a quoted cell that never ends, so the rest of the file would be inside it. */
    public const QUOTE_NOT_CLOSED = 'quote_not_closed';

    /** A table's line with more cells than there are columns, so its cells may stand in the wrong ones. */
    public const TOO_MANY_CELLS = 'too_many_cells';

    public const DATE_NOT_READ = 'date_not_read';

    public const AMOUNT_NOT_READ = 'amount_not_read';

    /** Every reason, in the order the checks run. */
    public const REASONS = [
        self::TOO_LARGE,
        self::EMPTY,
        self::PDF,
        self::NOT_TEXT,
        self::ENCODING,
        self::WEB_PAGE,
        self::NOT_A_STATEMENT,
        self::TOO_COMPLEX,
        self::TOO_MANY_LINES,
        self::SIGN_ON_ERROR,
        self::CUT_SHORT,
        self::DAMAGED,
        self::INVESTMENT_ONLY,
        self::STATEMENT_FAILED,
        self::NO_STATEMENT,
        self::NO_ACCOUNT_NUMBER,
        self::NO_LINES,
        self::QUOTE_NOT_CLOSED,
        self::TOO_MANY_CELLS,
        self::DATE_NOT_READ,
        self::AMOUNT_NOT_READ,
    ];

    /** The longest piece of the file that `text` holds, in bytes. */
    private const TEXT_LENGTH = 60;

    public ?string $text;

    /**
     * @param  string  $reason  one of REASONS
     * @param  int|null  $fileLine  the file's own line, counted from 1 as a text editor does, the column names included
     * @param  int|null  $number  for an OFX file: which statement line of the file it is, from 1 (such a file may be one long line)
     * @param  string|null  $text  what could not be read, or the name or code the reason's comment gives; cut to 60 bytes
     * @param  int|null  $limit  the limit the file is over
     * @param  CsvReading|null  $csv  for a line of a table that could not be read: the columns as they were taken, so a person can choose others
     */
    public function __construct(
        public string $reason,
        public ?int $fileLine = null,
        public ?int $number = null,
        ?string $text = null,
        public ?int $limit = null,
        public ?CsvReading $csv = null,
    ) {
        // The cut may fall inside a character; what is left of it goes too.
        $this->text = $text === null || strlen($text) <= self::TEXT_LENGTH
            ? $text
            : (string) preg_replace('/(?:[\xC2-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF4][\x80-\xBF]{0,2})$/', '', substr($text, 0, self::TEXT_LENGTH));
    }

    /** The same refusal with the table's columns beside it. */
    public function withCsv(CsvReading $csv): self
    {
        return new self($this->reason, $this->fileLine, $this->number, $this->text, $this->limit, $csv);
    }

    /** The reason in plain words, with the line's number where there is one. */
    public function sentence(): string
    {
        return match ($this->reason) {
            self::EMPTY => 'This file is empty.',
            self::TOO_LARGE => sprintf('This file is larger than %s bytes, the most that is read. Download a shorter period.', number_format((int) $this->limit)),
            self::TOO_MANY_LINES => sprintf('This file has more than %s lines, the most that is read. Download a shorter period.', number_format((int) $this->limit)),
            self::TOO_COMPLEX => 'This file has far more cells or tags than a statement has, so it was not read.',
            self::PDF => 'This file is a PDF. Download the statement as CSV, OFX or QFX instead.',
            self::WEB_PAGE => 'This file is a web page, not a statement. The bank may have signed you out before the download finished. Sign in there and download the file again.',
            self::NOT_TEXT => 'This file is not text, so it is not a CSV, OFX or QFX statement.',
            self::ENCODING => $this->text === null || preg_match('/^[A-Za-z0-9._: \-]+$/', $this->text) !== 1
                ? 'This file\'s text is in an encoding that is not read. UTF-8, UTF-16 with its mark and Windows-1252 are.'
                : sprintf('This file\'s text is in the encoding %s, or is damaged. UTF-8, UTF-16 with its mark and Windows-1252 are read.', $this->text),
            self::NOT_A_STATEMENT => 'This file holds no lines with a date and an amount, so it is not a CSV, OFX or QFX statement.',
            self::SIGN_ON_ERROR => sprintf('The bank answered this download with an error%s, so the file holds no statement. Download it again.', $this->code()),
            self::STATEMENT_FAILED => sprintf('The bank marks the statement in this file as failed%s, so it holds no lines. Download it again.', $this->code()),
            self::INVESTMENT_ONLY => 'This file holds an investment account only. Bank and credit card statements are read.',
            self::NO_STATEMENT => 'This file holds no bank or credit card statement.',
            self::NO_ACCOUNT_NUMBER => 'This file does not say which account it is for: it has no account number.',
            self::CUT_SHORT => 'This file stops before its end, so lines may be missing. Download it again.',
            self::DAMAGED => sprintf('This file is damaged%s, so a line could be missed or read wrongly. Download it again.', $this->place(' at ')),
            self::NO_LINES => 'This file has column names and no lines below them.',
            self::QUOTE_NOT_CLOSED => sprintf('A quotation mark opened on line %d of the file is never closed, so the lines after it cannot be told apart.', (int) $this->fileLine),
            self::TOO_MANY_CELLS => sprintf('Line %d of the file has more cells than there are columns, so it is not clear which is which.', (int) $this->fileLine),
            self::DATE_NOT_READ => sprintf('The date%s cannot be read. Nothing was read from the file.', $this->place(' of ')),
            self::AMOUNT_NOT_READ => sprintf('The amount%s cannot be read. Nothing was read from the file.', $this->place(' of ')),
            default => 'This file cannot be read as a statement.',
        };
    }

    private function code(): string
    {
        return preg_match('/^\d{1,6}$/', (string) $this->text) === 1 ? " (code {$this->text})" : '';
    }

    private function place(string $before): string
    {
        return match (true) {
            $this->number !== null && $this->fileLine !== null => "{$before}transaction {$this->number}, on line {$this->fileLine} of the file,",
            $this->fileLine !== null => ($before === ' of ' ? ' on ' : $before)."line {$this->fileLine} of the file",
            default => '',
        };
    }
}
