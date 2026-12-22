<?php

namespace App\Expenses;

use Anvil\Core\Money;
use App\Ledger\Balances;
use App\Ledger\Dates;
use App\Models\DocumentVoid;
use App\Models\LedgerAccount;
use App\Models\Transfer;
use InvalidArgumentException;

/**
 * What each card is owed (the expenses plan's sections E and J): the card
 * account's balance from every ledger line dated on or before a day, journal
 * entries too, so a void counts from the day of its reversal. Below zero, the
 * card owes the business (paid over, or refunded after it was paid).
 */
final class CardAccounts
{
    public const SUBTYPE = 'credit_card';

    public function __construct(private readonly Balances $balances) {}

    /**
     * Every card account in the chart's order; a retired one only while something is owed on it either way.
     *
     * @return list<array{account: LedgerAccount, owed: Money}>
     */
    public function on(string $date): array
    {
        $balances = $this->balances->asOf($date);
        $cards = [];

        foreach (LedgerAccount::query()->where('subtype', self::SUBTYPE)->orderBy('code')->get() as $card) {
            $owed = ($balances[$card->id] ?? Money::zero())->negated();

            if (! $card->isRetired() || ! $owed->isZero()) {
                $cards[] = ['account' => $card, 'owed' => $owed];
            }
        }

        return $cards;
    }

    /** @throws InvalidArgumentException the account is not a card account */
    public function owed(LedgerAccount $card, string $date): Money
    {
        if ($card->subtype !== self::SUBTYPE) {
            throw new InvalidArgumentException("{$card->code} {$card->name} is not a card account.");
        }

        return ($this->balances->asOf($date)[$card->id] ?? Money::zero())->negated();
    }

    /** The last transfer to a card dated on or before a day and not void, by its date and then the order recorded; or none. */
    public function lastPaid(LedgerAccount $card, string $date): ?Transfer
    {
        return Transfer::query()->where('to_account_id', $card->id)->where('transfer_date', '<=', $date)
            ->whereNotIn('id', DocumentVoid::query()->where('document_type', Transfer::DOCUMENT_TYPE)->select('document_id'))
            ->orderByDesc('transfer_date')->orderByDesc('id')->first();
    }

    /**
     * The transfer form "Pay this card" starts with (Transfers::record()'s
     * fields): to the card, dated the day given, for what is owed on it that
     * day. No amount when nothing is owed, and never the account to pay from:
     * the person chooses it.
     *
     * @return array{transfer_date: string, from_account_id: null, to_account_id: int, amount_minor: int|null, reference: null, memo: null}
     */
    public function payForm(LedgerAccount $card, string $date): array
    {
        $owed = $this->owed($card, Dates::require($date));

        return [
            'transfer_date' => $date,
            'from_account_id' => null,
            'to_account_id' => $card->id,
            'amount_minor' => $owed->isPositive() ? $owed->minor() : null,
            'reference' => null,
            'memo' => null,
        ];
    }
}
