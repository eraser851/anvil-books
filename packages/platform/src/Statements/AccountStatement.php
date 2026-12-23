<?php

namespace Anvil\Platform\Statements;

/**
 * One account's statement. A CSV file has one, and says nothing about its
 * account, its kind, its currency or its period; an OFX or QFX file may have
 * several, and two of them may be for the same account.
 */
final readonly class AccountStatement
{
    public const BANK = 'bank';

    public const CARD = 'card';

    /**
     * @param  string|null  $kind  BANK or CARD
     * @param  string|null  $currency  the three letters the file gives, in upper case; whether it is a currency the application takes is the application's question
     * @param  string|null  $startDate  the period the file states, YYYY-MM-DD; not worked out from the lines
     * @param  int|null  $balanceMinor  the bank's own balance, with the file's own sign
     * @param  string|null  $balanceDate  the date the bank gives it for
     * @param  bool  $signsLookReversed  there is a DEBIT, and every DEBIT is above zero: nothing is turned round, so ask
     * @param  list<StatementLine>  $lines  in the file's order; none for a month with nothing in it
     */
    public function __construct(
        public ?string $kind,
        public ?StatementAccount $account,
        public ?string $currency,
        public ?string $startDate,
        public ?string $endDate,
        public ?int $balanceMinor,
        public ?string $balanceDate,
        public bool $signsLookReversed,
        public array $lines,
    ) {}
}
