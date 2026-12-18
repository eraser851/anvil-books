<?php

namespace App\Ledger;

use Anvil\Core\Money;

/**
 * One line to post: an account, a signed amount in whole minor units (plus a
 * debit, minus a credit), and optionally a contact and a memo.
 *
 * The account is its id (an int) or its code (a string of digits, as a CSV
 * names it). An account that does not exist is not an error here: Posting
 * refuses it with a reason, as it does everything else.
 */
final readonly class LineInput
{
    public int $amountMinor;

    public function __construct(
        public int|string $account,
        int|Money $amount,
        public ?int $contactId = null,
        public ?string $memo = null,
    ) {
        $this->amountMinor = $amount instanceof Money ? $amount->minor() : $amount;

        if ($memo !== null && mb_strlen($memo) > 255) {
            throw new \InvalidArgumentException('A line\'s memo is at most 255 characters.');
        }
    }
}
