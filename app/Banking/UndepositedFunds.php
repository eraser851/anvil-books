<?php

namespace App\Banking;

use Anvil\Core\Clock;
use Anvil\Core\Money;
use App\Invoicing\DocumentVoids;
use App\Invoicing\SettlementForms;
use App\Ledger\Dates;
use App\Ledger\Reversal;
use App\Models\Contact;
use App\Models\CustomerPayment;
use App\Models\Deposit;
use App\Models\LedgerAccount;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What waits in undeposited funds (the bank import plan's section G): the
 * payments received into the account with that role, not void and in no deposit
 * that stands. It is worked out from the rows when it is asked for.
 *
 * On every date the account's balance is what waited that day plus whatever
 * else was posted to it, which on() names entry by entry: a journal entry, or
 * a balance carried in at the opening. With none of those, and everything paid
 * in, it is $0.00.
 *
 * It writes nothing and takes no lock.
 */
final class UndepositedFunds
{
    /** After how many days a waiting payment is worth a word on Home. The page is the bank import plan's order step 13. */
    public const WAITING_LONG_DAYS = 14;

    /** The account with the role, or null when there is none a payment can be received into (SettlementForms::isUndepositedFunds()). */
    public function account(): ?LedgerAccount
    {
        $account = LedgerAccount::query()->where('role', 'undeposited_funds')->first();

        return SettlementForms::isUndepositedFunds($account) ? $account : null;
    }

    /**
     * The payments that wait now, oldest first: what a new deposit can hold,
     * whatever their dates. The days are since the payment's date, 0 for one
     * dated after today.
     *
     * @return list<array{payment: CustomerPayment, customer: string, days: int}>
     */
    public function waiting(): array
    {
        $account = $this->account();

        if ($account === null) {
            return [];
        }

        $payments = self::query($account, null)->orderBy('payment_date')->orderBy('id')->get();
        $names = Contact::query()->whereIn('id', $payments->pluck('contact_id')->unique()->values()->all())->pluck('name', 'id');
        $today = new DateTimeImmutable(Clock::date());

        return $payments->map(static fn (CustomerPayment $payment): array => [
            'payment' => $payment,
            'customer' => (string) $names[$payment->contact_id],
            'days' => max(0, (int) (new DateTimeImmutable(Dates::plain((string) $payment->payment_date)))->diff($today)->format('%r%a')),
        ])->values()->all();
    }

    /**
     * How many payments wait in this account now, whether or not it still holds the role: what the chart asks before
     * the role moves or the account becomes a bank or card account (ruling R29).
     */
    public function waitingIn(LedgerAccount $account): int
    {
        return self::query($account, null)->count();
    }

    /**
     * The payments that have waited more than WAITING_LONG_DAYS days, oldest
     * first: what Home will say.
     *
     * @return list<array{payment: CustomerPayment, customer: string, days: int}>
     */
    public function waitingLong(): array
    {
        return array_values(array_filter($this->waiting(), static fn (array $row): bool => $row['days'] > self::WAITING_LONG_DAYS));
    }

    /**
     * The account on a date: its balance, what waited that day, and every
     * other line on it to that day. The balance is always the other two added
     * together.
     *
     * @return array{balance: Money, waiting: Money, other: list<array{entry_id: int, number: string, date: string, memo: string|null, amount: Money}>}
     */
    public function on(string $date): array
    {
        Dates::require($date);
        $account = $this->account();

        if ($account === null) {
            return ['balance' => Money::zero(), 'waiting' => Money::zero(), 'other' => []];
        }

        // The entries a payment, a deposit or a return posted, and the reversal of one: what "waiting" accounts for.
        $ours = static fn ($query) => $query->whereIn('source_type', [DocumentVoids::CUSTOMER_PAYMENT, Deposit::DOCUMENT_TYPE]);
        $other = DB::table('ledger_lines')->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.entry_id')
            ->where('ledger_lines.account_id', $account->id)
            ->where('ledger_lines.entry_date', '<=', $date)
            ->whereNotIn('ledger_entries.source_type', [DocumentVoids::CUSTOMER_PAYMENT, Deposit::DOCUMENT_TYPE])
            ->where(static fn ($query) => $query
                ->where('ledger_entries.source_type', '<>', Reversal::SOURCE_TYPE)
                ->orWhereNotIn('ledger_entries.reverses_entry_id', $ours(DB::table('ledger_entries')->select('id'))))
            ->orderBy('ledger_lines.entry_date')->orderBy('ledger_lines.id')
            ->get(['ledger_entries.id', 'ledger_entries.number', 'ledger_lines.entry_date', 'ledger_entries.memo', 'ledger_lines.amount_minor']);

        return [
            'balance' => Money::ofMinor((string) DB::table('ledger_lines')->where('account_id', $account->id)->where('entry_date', '<=', $date)->sum('amount_minor')),
            'waiting' => Money::ofMinor((string) self::query($account, $date)->sum('amount_minor')),
            'other' => array_values($other->map(static fn (object $line): array => [
                'entry_id' => (int) $line->id,
                'number' => (string) $line->number,
                'date' => Dates::plain((string) $line->entry_date),
                'memo' => $line->memo,
                'amount' => Money::ofMinor((string) $line->amount_minor),
            ])->all()),
        ];
    }

    /**
     * The payments into the account that are not void and in no deposit that
     * stands: as things are now, or, with a date, as they stood that day.
     *
     * @return Builder<CustomerPayment>
     */
    private static function query(LedgerAccount $account, ?string $on): Builder
    {
        $voidOf = static fn (string $type, string $id) => static fn ($query) => $query->selectRaw('1')->from('voids')
            ->where('voids.document_type', $type)->whereColumn('voids.document_id', $id)
            ->when($on !== null, static fn ($query) => $query->where('voids.void_date', '<=', $on));

        return CustomerPayment::query()->where('account_id', $account->id)
            ->when($on !== null, static fn (Builder $query) => $query->where('payment_date', '<=', $on))
            ->whereNotExists($voidOf(DocumentVoids::CUSTOMER_PAYMENT, 'customer_payments.id'))
            ->whereNotExists(static fn ($query) => $query->selectRaw('1')->from('deposit_lines')
                ->join('deposits', 'deposits.id', '=', 'deposit_lines.deposit_id')
                ->whereColumn('deposit_lines.customer_payment_id', 'customer_payments.id')
                ->when($on !== null, static fn ($query) => $query->where('deposits.deposit_date', '<=', $on))
                ->whereNotExists($voidOf(Deposit::DOCUMENT_TYPE, 'deposits.id')));
    }
}
