<?php

namespace App\Banking;

use App\Models\BankLine;

/**
 * A match on a statement with something of it on the other side of the end
 * date (ruling R1): a fee the bank took on August 31 and the books have on
 * September 1. It is a reason the books' balance differs from the bank's.
 */
final readonly class StraddlingMatch
{
    /**
     * @param  list<BankLine>  $bankLines  all of the match's, on both sides of the end date
     * @param  list<MoneyItem>  $books  the same
     * @param  int  $amountMinor  its bank lines dated by the end date less its lines in the books dated by then; never zero
     */
    public function __construct(
        public int $matchId,
        public array $bankLines,
        public array $books,
        public int $amountMinor,
    ) {}
}
