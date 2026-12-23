<?php

namespace Anvil\Platform\Statements;

/**
 * How an OFX or QFX file names the account a statement is for, exactly as
 * written. It holds the full account number: the application hashes what it
 * needs to know the account by, and stores no more than the last few characters.
 */
final readonly class StatementAccount
{
    /**
     * @param  string  $number  ACCTID
     * @param  string|null  $bankId  BANKID, a routing number; null for a card
     * @param  string|null  $branchId  BRANCHID, which some countries' banks need to tell two accounts apart
     * @param  string|null  $type  ACCTTYPE in upper case (CHECKING, SAVINGS, MONEYMRKT, CREDITLINE, CD); null for a card
     */
    public function __construct(
        public string $number,
        public ?string $bankId = null,
        public ?string $branchId = null,
        public ?string $type = null,
    ) {}

    /** The last four letters or digits of the number, or fewer when it is shorter. */
    public function lastFour(): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9]/', '', $this->number), -4);
    }
}
