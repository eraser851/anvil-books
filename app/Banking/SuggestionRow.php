<?php

namespace App\Banking;

/** A bank line, or a line in the books, as BankSuggestions compares them: only what a suggestion is made from. */
final readonly class SuggestionRow
{
    /**
     * @param  bool  $startItem  whether the id is of an item of the bank start, not of a money line
     * @param  int  $day  the date as a count of days
     * @param  string|null  $number  the check's number, its digits only
     * @param  bool  $payment  whether it is a customer's payment
     */
    public function __construct(
        public int $id,
        public bool $startItem,
        public string $date,
        public int $day,
        public int $amount,
        public ?string $number,
        public bool $payment,
    ) {}
}
