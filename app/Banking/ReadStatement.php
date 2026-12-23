<?php

namespace App\Banking;

use Anvil\Platform\Statements\Csv\CsvReading;
use Anvil\Platform\Statements\StatementLine;

/**
 * A file read for an account: what must still be asked, and, once nothing is,
 * its lines as Books takes them.
 */
final readonly class ReadStatement
{
    /** `asks`: the file holds several accounts. `accounts` lists them. */
    public const ACCOUNT = 'account';

    /** `asks`: the CSV columns. `csv` says what is not known and holds the guess. */
    public const COLUMNS = 'columns';

    /** `asks`: whether the file writes a purchase above zero. `firstLines` are the examples. */
    public const SIGNS = 'signs';

    /** `asks`: "Is this the account ending 4410?" BankImports::confirmAccount() takes the yes. */
    public const CONFIRM = 'confirm';

    /**
     * @param  string  $format  csv, ofx or qfx
     * @param  list<string>  $asks  the constants above, in the order they are asked
     * @param  list<array{number: int, kind: string|null, type: string|null, last_four: string|null, lines: int, first_date: string|null, last_date: string|null, fits: bool}>  $accounts  the file's accounts; `fits` says whether its kind is the chosen account's
     * @param  FileAccount|null  $fileAccount  which account the file says it is for; null for a CSV file
     * @param  string|null  $keptLastFour  the last four kept for the account when the file names another number: a card replaced, say
     * @param  bool  $signsInDoubt  whether the file raises the question of signs, answered or not
     * @param  bool  $turned  whether every sign was turned as it was read
     * @param  list<StatementLine>  $firstLines  the first five, as the file has them, no sign turned
     * @param  list<IncomingLine>  $lines  none while something is asked
     * @param  int  $zeroLines  lines of 0.00, which are left out and in no count
     * @param  int|null  $balanceMinor  the bank's own balance, with the ledger's sign
     * @param  array<string, int>  $leftOut  StatementFile::$leftOut: what else the file holds that is not read
     */
    public function __construct(
        public string $format,
        public array $asks,
        public array $accounts = [],
        public ?FileAccount $fileAccount = null,
        public ?string $keptLastFour = null,
        public ?CsvReading $csv = null,
        public bool $signsInDoubt = false,
        public bool $turned = false,
        public array $firstLines = [],
        public array $lines = [],
        public int $zeroLines = 0,
        public ?int $balanceMinor = null,
        public ?string $balanceDate = null,
        public array $leftOut = [],
    ) {}
}
