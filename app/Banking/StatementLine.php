<?php

namespace App\Banking;

/** One line of the bank's on a statement: what it is in the books, and the bank's balance after it. */
final readonly class StatementLine
{
    /**
     * @param  string  $description  the bank's words as the row keeps them; BankWords::shown() before anyone sees them
     * @param  int  $balance  the bank's balance after the line, in the order of the days
     * @param  int|null  $matchId  the standing match that holds it, or null while it is not matched
     * @param  list<MoneyItem>  $books  the match's side in the books; none for bank lines that add up to $0.00 alone
     */
    public function __construct(
        public int $bankLineId,
        public string $date,
        public string $description,
        public ?string $checkNumber,
        public int $amountMinor,
        public int $balance,
        public ?int $matchId,
        public array $books,
    ) {}
}
