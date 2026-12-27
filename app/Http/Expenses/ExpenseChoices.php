<?php

namespace App\Http\Expenses;

use App\Bills\PayablesSettings;
use App\Expenses\ExpenseAccounts;
use App\Expenses\ExpenseForms;
use App\Expenses\VendorRefunds;
use App\Http\Books\Choices;
use App\Http\Sales\Settling;
use App\Ledger\Chart;
use App\Ledger\Dates;
use App\Ledger\Refusal;
use App\Models\Contact;
use App\Models\DocumentVoid;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use Illuminate\Support\Collection;

/**
 * The lists the expense pages pick from (mockups/books-0.8, BM135). A form
 * offers only what the service takes: the vendors in use, the bank and card
 * accounts, and for a line every account ExpenseAccounts lets one name, grouped
 * by what kind of account it is, expenses first. The list's filters offer
 * everything a document may name, retired ones too, marked "(retired)".
 *
 * A group is ['label' => string, 'options' => list<[id, words]>].
 */
final class ExpenseChoices
{
    /** The subtypes in the order a line's picker lists them; any other comes after. */
    private const PICKER = [
        'expense', 'cost_of_sales', 'other_expense',
        'other_current_asset', 'fixed_asset', 'accumulated_depreciation', 'other_asset',
        'payable', 'other_current_liability', 'long_term_liability',
        'owners_equity', 'owners_draws',
        'income', 'other_income',
    ];

    /** The most expenses the refund form lists for a vendor: the newest. */
    public const MOST_REFUNDABLE = 100;

    /** @return Collection<int, LedgerAccount> every account, by id, in the chart's order */
    public static function chart(): Collection
    {
        return LedgerAccount::query()->orderBy('code')->get()->keyBy('id');
    }

    /**
     * The vendors in use, and the contact the form names.
     *
     * @param  list<int>  $also  more contacts to offer, in use or not
     * @return list<array{0: int, 1: string}>
     */
    public static function vendors(string $named = '', array $also = []): array
    {
        return self::contacts(static fn ($query) => $query->where(static fn ($inUse) => $inUse->where('is_vendor', true)->whereNull('retired_at'))->orWhereIn('id', [ctype_digit($named) ? (int) $named : 0, ...$also]));
    }

    /** @return list<array{0: int, 1: string}> every vendor, and every contact an expense or a bill names */
    public static function everyVendor(): array
    {
        return self::contacts(static fn ($query) => $query->where('is_vendor', true)->orWhereIn('id', Expense::query()->whereNotNull('contact_id')->select('contact_id'))->orWhereIn('id', VendorBill::query()->select('contact_id')));
    }

    /**
     * The expenses a refund may name: the vendor's, not void, newest first, at most MOST_REFUNDABLE; and the one the
     * form names, whatever it is, so a refused form comes back as sent.
     *
     * @param  string  $date  the refund's date: an expense of another year says its year
     * @return list<array{0: int, 1: string}> "Expense 4, May 10: 418.60", with what is left of it when some was refunded
     */
    public static function refundable(string $vendor, string $named, string $date): array
    {
        $void = DocumentVoid::query()->where('document_type', Expense::DOCUMENT_TYPE)->select('document_id');
        $expenses = ! ctype_digit($vendor) ? collect() : Expense::query()->where('kind', Expense::KIND_EXPENSE)->where('contact_id', (int) $vendor)
            ->whereNotIn('id', $void)->orderByDesc('expense_date')->orderByDesc('id')->limit(self::MOST_REFUNDABLE)->get();
        $sent = ctype_digit($named) && ! $expenses->contains('id', (int) $named) ? Expense::query()->find((int) $named) : null;

        return $expenses->concat($sent === null ? [] : [$sent])->map(static function (Expense $expense) use ($date): array {
            $on = Dates::plain((string) $expense->expense_date);
            $left = app(VendorRefunds::class)->leftToRefund($expense);

            return [$expense->id, sprintf(
                '%s, %s: %s%s', $expense->label(), Dates::parse($on)->format(substr($on, 0, 4) === substr($date, 0, 4) ? 'F j' : 'F j, Y'),
                $expense->amount()->plain(), $left === $expense->amount_minor ? '' : ', '.Settling::plain($left).' left',
            )];
        })->values()->all();
    }

    /**
     * The bank and card accounts money may be paid from (or, for the list's filter, was).
     *
     * @param  Collection<int, LedgerAccount>  $chart
     * @return list<array{label: string, options: list<array{0: int, 1: string}>}>
     */
    public static function moneyAccounts(Collection $chart, bool $retiredToo = false): array
    {
        return self::grouped(
            $chart->filter(static fn (LedgerAccount $account): bool => $retiredToo ? in_array($account->subtype, ExpenseAccounts::MONEY_SUBTYPES, true) : ExpenseAccounts::isMoney($account)),
            ExpenseAccounts::MONEY_SUBTYPES,
            static fn (string $subtype): string => Chart::SUBTYPE_LABELS[$subtype],
        );
    }

    /**
     * The accounts a line may name.
     *
     * @param  Collection<int, LedgerAccount>  $chart
     * @param  (\Closure(LedgerAccount): list<Refusal>)|null  $refusals  why a line may not name one: an expense's (ExpenseAccounts), or a bill's (App\Bills\BillAccounts)
     * @return list<array{label: string, options: list<array{0: int, 1: string}>}>
     */
    public static function lineAccounts(Collection $chart, ?\Closure $refusals = null): array
    {
        // Once bills have a start date, payables move only through them: an expense's line would be refused.
        $offered = $refusals !== null
            ? static fn (LedgerAccount $account): bool => $refusals($account) === []
            : static fn (LedgerAccount $account): bool => ExpenseAccounts::refusals($account) === [] && ! app(PayablesSettings::class)->keeps($account);

        return self::grouped($chart->filter($offered), self::PICKER, self::kindOfAccount(...));
    }

    /**
     * The accounts a document's lines may be on, for the list's filter: all but the bank and card accounts.
     *
     * @param  Collection<int, LedgerAccount>  $chart
     * @return list<array{label: string, options: list<array{0: int, 1: string}>}>
     */
    public static function listedAccounts(Collection $chart): array
    {
        return self::grouped($chart->reject(static fn (LedgerAccount $account): bool => in_array($account->subtype, ExpenseAccounts::MONEY_SUBTYPES, true)), self::PICKER, self::kindOfAccount(...));
    }

    /** @return array<string, string> method => "Debit card", in the order the forms list them */
    public static function methods(): array
    {
        return array_map('ucfirst', ExpenseForms::METHOD_WORDS);
    }

    /** "Asset, fixed asset"; "Expense", where the type and the subtype are one word. */
    private static function kindOfAccount(string $subtype): string
    {
        [$type, $kind] = [Chart::TYPE_LABELS[Chart::SUBTYPES[$subtype]], Chart::SUBTYPE_LABELS[$subtype]];

        return $type === $kind ? $type : "{$type}, ".lcfirst($kind);
    }

    /**
     * @param  Collection<int, LedgerAccount>  $accounts
     * @param  list<string>  $order  subtypes
     * @param  \Closure(string): string  $label
     * @return list<array{label: string, options: list<array{0: int, 1: string}>}>
     */
    private static function grouped(Collection $accounts, array $order, \Closure $label): array
    {
        $bySubtype = $accounts->groupBy('subtype');
        $groups = [];

        foreach (array_unique([...$order, ...$bySubtype->keys()->all()]) as $subtype) {
            if ($bySubtype->has($subtype)) {
                $groups[] = ['label' => $label($subtype), 'options' => $bySubtype[$subtype]->map(static fn (LedgerAccount $account): array => [$account->id, Choices::accountLabel($account)])->values()->all()];
            }
        }

        return $groups;
    }

    /** @return list<array{0: int, 1: string}> */
    private static function contacts(\Closure $which): array
    {
        return Contact::query()->where($which)->orderBy('name')->orderBy('id')->get()
            ->map(static fn (Contact $contact): array => [$contact->id, $contact->name.($contact->retired_at !== null ? ' (retired)' : '')])->all();
    }
}
