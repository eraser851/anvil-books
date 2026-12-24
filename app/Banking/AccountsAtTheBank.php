<?php

namespace App\Banking;

use App\Expenses\ExpenseAccounts;
use App\Ledger\Dates;
use App\Models\BankAccount;
use App\Models\BankImport;
use App\Models\BankLine;
use App\Models\BankStart;
use App\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every bank and card account as the Bank page lists it: started or not, how
 * many of the bank's lines are still to match, the last balance known to be
 * the bank's, and the day it is reconciled through. It only reads, plainly.
 */
final class AccountsAtTheBank
{
    public function __construct(
        private readonly BankStartReading $starts,
        private readonly BankLineReading $lines,
        private readonly BankMatchReading $matches,
        private readonly StatementReading $statements,
    ) {}

    /**
     * The accounts in use, by code.
     *
     * @return list<array{account: LedgerAccount, start: BankStart|null, to_match: int, balance: array{date: string, minor: int}|null, reconciled_through: string|null, last_four: string|null}>
     */
    public function all(): array
    {
        $accounts = LedgerAccount::query()->whereIn('subtype', ExpenseAccounts::MONEY_SUBTYPES)->whereNull('retired_at')->orderBy('code')->get();
        $lastFours = BankAccount::query()->pluck('last_four', 'account_id')->all();

        return array_values($accounts->map(function (LedgerAccount $account) use ($lastFours): array {
            $start = $this->starts->standing($account->id);

            return [
                'account' => $account,
                'start' => $start,
                'to_match' => $start === null ? 0 : $this->toMatch($start)->count(),
                'balance' => $start === null ? null : $this->lastBalance($start),
                'reconciled_through' => $start === null ? null : $this->lines->reconciledThrough($account->id),
                'last_four' => $lastFours[$account->id] ?? null,
            ];
        })->all());
    }

    /**
     * The bank's lines of an account that no match holds yet.
     *
     * @return Builder<BankLine>
     */
    public function toMatch(BankStart $start): Builder
    {
        return $this->matches->unmatched($this->lines->counting($start), BankMatchReading::BANK_LINE);
    }

    /**
     * The newest balance the bank itself gave: the bank start's, one a file carried, or a finished statement's closing
     * balance. Never one worked out here.
     *
     * @return array{date: string, minor: int}
     */
    public function lastBalance(BankStart $start): array
    {
        $given = [['date' => Dates::plain($start->start_date), 'minor' => $start->bank_minor]];
        $statement = $this->statements->latest($start->account_id);
        $import = BankImport::query()->where('account_id', $start->account_id)->whereDoesntHave('removal')
            ->whereNotNull('bank_balance_minor')->whereNotNull('bank_balance_date')->orderByDesc('bank_balance_date')->orderByDesc('id')->first();

        if ($statement !== null) {
            $given[] = ['date' => Dates::plain((string) $statement->end_date), 'minor' => $statement->closing_minor];
        }

        if ($import !== null) {
            $given[] = ['date' => Dates::plain((string) $import->bank_balance_date), 'minor' => (int) $import->bank_balance_minor];
        }

        // On one day the later kind stands: the file's after the statement's, that after the start's.
        return array_reduce($given, static fn (?array $last, array $one): array => $last === null || $one['date'] >= $last['date'] ? $one : $last);
    }
}
