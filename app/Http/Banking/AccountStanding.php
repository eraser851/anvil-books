<?php

namespace App\Http\Banking;

use Anvil\Core\Clock;
use App\Banking\AccountsAtTheBank;
use App\Banking\BankStartReading;
use App\Banking\StatementReading;
use App\Ledger\Balances;
use App\Ledger\Dates;
use App\Models\BankStart;
use App\Models\LedgerAccount;
use App\Models\Reconciliation;

/**
 * Where a bank or card account stands with the bank, for the pages that show
 * the account itself: the general ledger of it, its details and a card's page
 * (mockups/books-0.9, account-checking).
 */
final class AccountStanding
{
    public function __construct(
        private readonly BankStartReading $starts,
        private readonly AccountsAtTheBank $accounts,
        private readonly StatementReading $statements,
        private readonly Balances $balances,
    ) {}

    /**
     * Null for an account with no bank start: nothing is known of the bank's side then.
     *
     * @return array{account: LedgerAccount, start: BankStart, today: string, books: int, last: array{date: string, minor: int}, outstanding: array{count: int, minor: int}, latest: Reconciliation|null, to_match: int}|null
     */
    public function of(?LedgerAccount $account): ?array
    {
        $start = $account === null ? null : $this->starts->standing($account->id);

        if ($account === null || $start === null) {
            return null;
        }

        $today = Clock::date();
        // Until the day after its start there is no statement to work out, so nothing is outstanding but what the start says.
        $now = $today > Dates::plain($start->start_date) ? $this->statements->upTo($start, $today, null) : null;

        return [
            'account' => $account, 'start' => $start, 'today' => $today,
            'books' => ($this->balances->asOf($today)[$account->id] ?? null)?->minor() ?? 0,
            'last' => $this->accounts->lastBalance($start),
            'outstanding' => $now === null ? ['count' => 0, 'minor' => 0] : ['count' => count($now->outstanding), 'minor' => $now->outstandingTotal()],
            'latest' => $this->statements->latest($account->id),
            'to_match' => $this->accounts->toMatch($start)->count(),
        ];
    }
}
