<?php

namespace App\Http\Sales;

use App\Http\Books\Choices;
use App\Models\Contact;
use App\Models\Item;
use App\Models\LedgerAccount;

/**
 * The lists a sales form picks from: the customers, the income accounts and
 * the items in use, each with a retired one only when the form already names
 * it, marked "(retired)", as the ledger's forms do (App\Http\Books\Choices).
 */
final class SalesChoices
{
    /**
     * @param  list<int>  $named  the customers the form already names
     * @return list<array{0: int, 1: string}>
     */
    public static function customers(array $named = []): array
    {
        return Contact::query()
            ->where(static fn ($query) => $query->where(static fn ($inUse) => $inUse->where('is_customer', true)->whereNull('retired_at'))->orWhereIn('id', $named))
            ->orderBy('name')->orderBy('id')
            ->get()
            ->map(static fn (Contact $contact): array => [$contact->id, $contact->name.($contact->retired_at !== null ? ' (retired)' : '')])
            ->all();
    }

    /**
     * Who an estimate may be for: any contact that is not retired (R237), the
     * customers first and then everyone who is not one yet, vendors too.
     *
     * @param  list<int>  $named  the contact the form already names
     * @return array<string, list<array{0: int, 1: string}>> the group's words => its contacts; an empty group is left out
     */
    public static function estimateContacts(array $named = []): array
    {
        $groups = ['Customers' => [], 'Not customers yet' => []];

        foreach (Contact::query()->where(static fn ($query) => $query->whereNull('retired_at')->orWhereIn('id', $named))->orderBy('name')->orderBy('id')->get() as $contact) {
            $groups[$contact->is_customer ? 'Customers' : 'Not customers yet'][] = [$contact->id, $contact->name.($contact->retired_at !== null ? ' (retired)' : '')];
        }

        return array_filter($groups);
    }

    /**
     * The income accounts that are not retired, and any account the form already names.
     *
     * @param  list<int>  $named
     * @return list<array{0: int, 1: string}>
     */
    public static function incomeAccounts(array $named = []): array
    {
        return LedgerAccount::query()
            ->where(static fn ($query) => $query->where(static fn ($inUse) => $inUse->where('type', 'income')->whereNull('retired_at'))->orWhereIn('id', $named))
            ->orderBy('code')
            ->get()
            ->map(static fn (LedgerAccount $account): array => [$account->id, Choices::accountLabel($account)])
            ->all();
    }

    /**
     * @param  list<int>  $named  the items the form already names
     * @return list<array{0: int, 1: string}>
     */
    public static function items(array $named = []): array
    {
        return Item::query()
            ->where(static fn ($query) => $query->whereNull('retired_at')->orWhereIn('id', $named))
            ->orderBy('name')->orderBy('id')
            ->get()
            ->map(static fn (Item $item): array => [$item->id, $item->name.($item->retired_at !== null ? ' (retired)' : '')])
            ->all();
    }
}
