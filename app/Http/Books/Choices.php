<?php

namespace App\Http\Books;

use App\Models\Contact;
use App\Models\LedgerAccount;

/**
 * The lists a ledger form picks from (mockups/books-0.6, NOTES.md: "retired
 * accounts"): an entry's account list holds the accounts in use, and a
 * retired one only when the entry already names it, marked "(retired)"; a
 * report's account filter holds every account. Contacts likewise, and only
 * customers and vendors: a contact of neither kind is asked for an estimate
 * and has nothing in the books, so it is offered only when named already.
 */
final class Choices
{
    /**
     * @param  list<int>  $named  the accounts the entry already names
     * @return list<array{0: int, 1: string}>
     */
    public static function accounts(array $named = []): array
    {
        return LedgerAccount::query()
            ->where(static fn ($query) => $query->whereNull('retired_at')->orWhereIn('id', $named))
            ->orderBy('code')
            ->get()
            ->map(static fn (LedgerAccount $account): array => [$account->id, self::accountLabel($account)])
            ->all();
    }

    /** Every account, for a report's filter. @return list<array{0: int, 1: string}> */
    public static function allAccounts(): array
    {
        return LedgerAccount::query()->orderBy('code')->get()
            ->map(static fn (LedgerAccount $account): array => [$account->id, self::accountLabel($account)])
            ->all();
    }

    /**
     * @param  list<int>  $named  the contacts the entry already names
     * @return list<array{0: int, 1: string}>
     */
    public static function contacts(array $named = []): array
    {
        return Contact::query()
            ->where(static fn ($query) => $query
                ->where(static fn ($offered) => $offered->whereNull('retired_at')->where(static fn ($kind) => $kind->where('is_customer', true)->orWhere('is_vendor', true)))
                ->orWhereIn('id', $named))
            ->orderBy('name')
            ->get()
            ->map(static fn (Contact $contact): array => [$contact->id, $contact->name.($contact->retired_at !== null ? ' (retired)' : '')])
            ->all();
    }

    public static function accountLabel(LedgerAccount $account): string
    {
        return "{$account->code} {$account->name}".($account->retired_at !== null ? ' (retired)' : '');
    }
}
