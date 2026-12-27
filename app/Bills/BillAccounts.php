<?php

namespace App\Bills;

use App\Expenses\ExpenseAccounts;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\LedgerAccount;

/**
 * Which accounts a bill's line may name (the bills plan's section A): those an
 * expense's line may (App\Expenses\ExpenseAccounts), less payables, which the
 * bill's own total goes to.
 *
 * What an expense's line is told of a bank or card account, to use a transfer,
 * is no help on a bill, so a bill says what to do instead; of any other
 * account it says what an expense says.
 */
final class BillAccounts
{
    /**
     * Why a line may not name the account: every reason, none when it may.
     *
     * @param  LedgerAccount|null  $account  null when there is no such account
     * @param  int|null  $line  the form's line, the first is 1
     * @return list<Refusal>
     */
    public static function refusals(?LedgerAccount $account, ?int $line = null): array
    {
        $name = $account === null ? '' : "{$account->code} {$account->name}";
        $own = match (true) {
            $account?->role === 'payables' => "{$name} holds what you owe vendors, and the bill's total goes there by itself. A bill's line says what the bill is for.",
            in_array($account?->subtype, ExpenseAccounts::MONEY_SUBTYPES, true) => "{$name} is one of your own money accounts. A bill's line says what the bill is for; the account is chosen when you record its payment.",
            default => null,
        };

        $refusals = [];

        foreach (ExpenseAccounts::refusals($account, $line) as $refusal) {
            if ($refusal->reason !== Reasons::ACCOUNT_NOT_ALLOWED_ON_EXPENSE) {
                $refusals[] = $refusal;
            } elseif ($own === null) {
                $refusals[] = Refusal::of(Reasons::ACCOUNT_NOT_ALLOWED_ON_BILL, $refusal->sentence, $line);
            }
        }

        if ($own !== null) {
            $refusals[] = Refusal::of(Reasons::ACCOUNT_NOT_ALLOWED_ON_BILL, $own, $line);
        }

        return $refusals;
    }
}
