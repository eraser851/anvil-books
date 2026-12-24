<?php

namespace App\Banking;

use App\Ledger\EntrySources;
use App\Models\Deposit;

/**
 * Deposits in the ledger's registry of entry sources (App\Ledger\EntrySources),
 * so the journal and an entry's page say "Deposit 3". A deposit has no page
 * yet, so there is no link: the route is named here when the pages are built
 * (the bank import plan's order step 13).
 *
 * A deposit's entry is reversed only by the deposit's own void, made by
 * Deposits. A return's ("Return 3") is reversed by nothing: a return is never
 * voided (R15), and Deposits never says it is voiding one.
 */
final class DepositSources
{
    public static function register(EntrySources $sources): void
    {
        $sources->register(
            Deposits::SOURCE_TYPE,
            static fn (array $ids): array => Deposit::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'kind'])
                ->mapWithKeys(static fn (Deposit $deposit): array => [$deposit->id => ['before' => '', 'name' => $deposit->label()]])->all(),
            null,
            'deposit',
            'by a void',
            'Void of',
            static fn (int $entryId): bool => Deposits::isVoiding($entryId),
        );
    }
}
