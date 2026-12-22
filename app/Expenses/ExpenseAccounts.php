<?php

namespace App\Expenses;

use App\Ledger\Chart;
use App\Ledger\Reasons;
use App\Ledger\Refusal;
use App\Models\LedgerAccount;

/**
 * Which accounts a payment may name (the expenses plan's section C).
 *
 * The money account, the one paid from or into: subtype bank or credit_card,
 * not retired.
 *
 * A line may name any account that is not retired except: a bank or card
 * account (that is a transfer); receivables (invoicing's); the account with
 * the sales tax payable role (the sales tax payment's, so the sales tax
 * summary stays whole); and the accounts with the roles undeposited funds,
 * card processor clearing, retained earnings and opening balance equity,
 * which the books keep for themselves. So a line may be an expense, a loan's
 * principal, equipment, the owner's draws, or a bill on payables. A vendor's
 * default account keeps the same rule: it is where a line starts.
 */
final class ExpenseAccounts
{
    /** The subtypes money is paid from and into. */
    public const MONEY_SUBTYPES = ['bank', 'credit_card'];

    /** The roles a line may not name beside receivables and sales tax payable. */
    public const ROLES_KEPT = ['undeposited_funds', 'card_processor_clearing', 'retained_earnings', 'opening_balance_equity'];

    /** Whether money may be paid from (or into) the account. */
    public static function isMoney(?LedgerAccount $account): bool
    {
        return $account !== null && ! $account->isRetired() && in_array($account->subtype, self::MONEY_SUBTYPES, true);
    }

    /**
     * Why a line may not name the account: every reason, none when it may.
     *
     * @param  LedgerAccount|null  $account  null when there is no such account
     * @param  int|null  $line  the form's line, the first is 1
     * @param  bool  $inTaxPayment  whether the line is one of a sales tax payment's other lines
     * @return list<Refusal>
     */
    public static function refusals(?LedgerAccount $account, ?int $line = null, bool $inTaxPayment = false): array
    {
        if ($account === null) {
            return [Refusal::of(Reasons::UNKNOWN_ACCOUNT, 'Choose an account that is in the chart.', $line)];
        }

        $refusals = [];
        $name = "{$account->code} {$account->name}";

        if ($account->isRetired()) {
            $refusals[] = Refusal::of(Reasons::RETIRED_ACCOUNT, "{$name} is retired, so nothing new can be put on it.", $line);
        }

        $why = match (true) {
            $account->subtype === 'bank' => "{$name} is a bank account. Use Transfer to move money between your own accounts.",
            $account->subtype === 'credit_card' => "{$name} is a card account. Use Transfer to move money between your own accounts.",
            $account->role === 'receivables' => "{$name} holds what customers owe, which moves only through invoicing.",
            $account->role === 'sales_tax_payable' && $inTaxPayment => "{$name} holds the sales tax you collected. Give it as the tax collected, paid over, not as another line.",
            $account->role === 'sales_tax_payable' => "{$name} holds the sales tax you collected. Use the sales tax payment, so the sales tax summary stays whole.",
            in_array($account->role, self::ROLES_KEPT, true) => sprintf('%s has the role %s, which the books keep for themselves.', $name, Chart::ROLE_LABELS[$account->role]),
            default => null,
        };

        if ($why !== null) {
            $refusals[] = Refusal::of(Reasons::ACCOUNT_NOT_ALLOWED_ON_EXPENSE, $why, $line);
        }

        return $refusals;
    }
}
