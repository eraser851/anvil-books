<?php

namespace Anvil\Platform\Statements;

use Anvil\Platform\Statements\Csv\CsvReading;

/** What a statement file holds, once it could be read. */
final readonly class StatementFile
{
    public const CSV = 'csv';

    public const OFX = 'ofx';

    /** OFX with the Intuit tags Quicken looks for. */
    public const QFX = 'qfx';

    /** `leftOut`: investment accounts beside the bank or card statements. */
    public const INVESTMENT_ACCOUNTS = 'investment_accounts';

    /** `leftOut`: statements the bank marks as failed, beside others that are not. */
    public const FAILED_STATEMENTS = 'failed_statements';

    /** `leftOut`: lines the bank lists as pending, which it may still change. */
    public const PENDING_LINES = 'pending_lines';

    /** `leftOut`: balances that could not be read. The lines are not touched by it. */
    public const BALANCES_NOT_READ = 'balances_not_read';

    /**
     * @param  string  $format  CSV, OFX or QFX, told from the content
     * @param  string  $encoding  TextEncoding's name for how the text was read
     * @param  list<AccountStatement>  $statements  none while a CSV file waits for an answer (needsAnswers())
     * @param  string|null  $version  the OFX version the header gives, such as "102" or "220"
     * @param  string|null  $institution  the bank's name in the file
     * @param  string|null  $institutionId  FID, or Intuit's id for the bank when there is no FID
     * @param  array<string, int>  $leftOut  how many of each thing above the file holds that is not in `statements`; say so to the person
     * @param  CsvReading|null  $csv  for a CSV file: its columns, how they were taken, and what must be asked
     */
    public function __construct(
        public string $format,
        public string $encoding,
        public array $statements,
        public ?string $version = null,
        public ?string $institution = null,
        public ?string $institutionId = null,
        public array $leftOut = [],
        public ?CsvReading $csv = null,
    ) {}

    /** Whether a person must answer something about the columns before the lines can be read. */
    public function needsAnswers(): bool
    {
        return $this->csv !== null && $this->csv->asks !== [];
    }
}
