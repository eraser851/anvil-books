<?php

namespace Anvil\Platform\Statements;

/**
 * One line of a statement, as the bank wrote it. Nothing is worked out, turned
 * round or tidied but the blank space at either end of a text.
 */
final readonly class StatementLine
{
    /** `correction`: the bank takes back the line whose id is in `correctsId`; this line is not a movement of its own. */
    public const DELETE = 'DELETE';

    /** `correction`: this line stands in place of the one whose id is in `correctsId`. */
    public const REPLACE = 'REPLACE';

    /**
     * @param  int  $number  which statement line of the file it is, from 1, every account counted together
     * @param  int  $fileLine  the file's own line it starts on, from 1 as a text editor counts, column names and blank lines included
     * @param  string  $date  YYYY-MM-DD
     * @param  int  $amountMinor  in the currency's smallest unit, with the file's own sign; it can be 0
     * @param  string  $description  '' when the bank gives no words at all
     * @param  string|null  $bankId  the bank's id for the line (FITID), as written; null in a CSV file, or where the bank left it out
     * @param  string|null  $type  the bank's kind of line (TRNTYPE: DEBIT, CHECK, FEE...), in upper case; null in a CSV file
     * @param  int|null  $balanceMinor  the balance after the line, where a CSV file has a column of them
     * @param  string|null  $currency  only when the line says its amount is in another currency than the statement's (OFX CURRENCY)
     * @param  string|null  $correction  DELETE or REPLACE, when the bank says this line corrects an earlier one
     */
    public function __construct(
        public int $number,
        public int $fileLine,
        public string $date,
        public int $amountMinor,
        public string $description,
        public ?string $memo = null,
        public ?string $checkNumber = null,
        public ?string $bankId = null,
        public ?string $type = null,
        public ?int $balanceMinor = null,
        public ?string $currency = null,
        public ?string $correction = null,
        public ?string $correctsId = null,
    ) {}
}
