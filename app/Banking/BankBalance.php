<?php

namespace App\Banking;

use Anvil\Core\Money;
use App\Models\LedgerAccount;

/**
 * A bank's balance, between the way a statement prints it and the way Books
 * keeps it (the bank import plan's section C, T9). Books keeps the ledger's
 * sign on every account: money in a bank account is plus, and what a card is
 * owed is minus. A card's statement prints what is owed with no sign, so a
 * card's balance is typed and read as "owed".
 */
final class BankBalance
{
    /**
     * A balance as it was typed, as Books keeps it.
     *
     * @param  bool  $owed  whether it was typed as what the card is owed; false on a bank account, and on a card that owes the person
     */
    public static function stored(int $typedMinor, bool $owed): int
    {
        return $owed ? -$typedMinor : $typedMinor;
    }

    /** "$5,747.65" on a bank account; "$125.00 owed", or "$20.00 owed to you", on a card. */
    public static function words(LedgerAccount $account, int $minor): string
    {
        $amount = Money::ofMinor($minor);

        return match (true) {
            $account->subtype !== 'credit_card' => $amount->format(),
            $minor > 0 => $amount->formatUnsigned().' owed to you',
            default => $amount->formatUnsigned().' owed',
        };
    }
}
