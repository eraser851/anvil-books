<?php

namespace App\Expenses;

use Anvil\Core\Money;
use App\Bills\BillCosts;
use App\Ledger\Dates;
use App\Ledger\Reports\ByContact;
use App\Ledger\Reports\Earnings;
use App\Models\Contact;
use App\Models\LedgerAccount;

/**
 * The vendors, read (the expenses plan's section J): the list, and one
 * vendor's page.
 *
 *  - Paid this year and last year: the calendar year of the day asked for and
 *    the one before, each whole, from the vendor's documents (PaidToVendors:
 *    refunds lower it, void ones count nothing, journal entries are not
 *    counted).
 *  - Payables owed: the ledger's payables naming the vendor, on the day asked
 *    for (ByContact), so journal entries count there, and a void by the date
 *    of its reversal.
 *  - A page's totals by account and its documents: those dated in the dates
 *    chosen. Void documents are listed, with the void's date, and left out of
 *    the totals. An account that comes to zero is left out.
 *  - With bills (the bills plan's section G) the totals by account hold the
 *    lines of its bills less those of its credits too, by their own dates
 *    (App\Bills\BillCosts), and the documents its payments of bills and what it
 *    paid back of its credits; those have no lines, so nothing counts twice.
 *    So the total by account is what was bought, and what was paid is the
 *    years' figures.
 */
final class VendorReading
{
    public function __construct(
        private readonly PaidToVendors $paid,
        private readonly ByContact $byContact,
        private readonly ExpenseList $list,
    ) {}

    /**
     * Every contact marked a vendor, retired ones too, by name; and any other
     * contact with a figure here, so that nothing paid or owed is left unseen.
     *
     * @return list<array{contact: Contact, default_account: LedgerAccount|null, paid_this_year: Money, paid_last_year: Money, payables: Money}>
     */
    public function all(string $on): array
    {
        [$thisYear, $lastYear, $payables] = [$this->paid->byContact(self::year($on)), $this->paid->byContact(self::year($on) - 1), $this->payables($on)];
        $rows = [];

        foreach (self::sorted(Contact::query()->with('defaultAccount')->get()->all()) as $contact) {
            if ($contact->is_vendor || isset($thisYear[$contact->id]) || isset($lastYear[$contact->id]) || isset($payables[$contact->id])) {
                $rows[] = [
                    'contact' => $contact,
                    'default_account' => $contact->defaultAccount,
                    'paid_this_year' => $thisYear[$contact->id] ?? Money::zero(),
                    'paid_last_year' => $lastYear[$contact->id] ?? Money::zero(),
                    'payables' => $payables[$contact->id] ?? Money::zero(),
                ];
            }
        }

        return $rows;
    }

    /**
     * One vendor's page: its documents from one date to another, both
     * included, oldest first, and its figures on a day.
     *
     * @return array{
     *     contact: Contact, default_account: LedgerAccount|null, from: string, to: string, on: string,
     *     paid_this_year: Money, paid_last_year: Money, payables: Money,
     *     by_account: list<array{account: LedgerAccount, amount: Money}>, total: Money,
     *     documents: list<array{id: int, label: string, kind: string, date: string, method: string|null, reference: string|null, vendor_id: int|null, vendor: string|null, money_account: LedgerAccount, account: LedgerAccount|null, lines: int, account_words: string, amount: Money, receipts: int, void_date: string|null}>,
     * }
     */
    public function page(Contact $vendor, string $from, string $to, string $on): array
    {
        $filter = new ExpenseFilter($from, $to, $vendor->id, showVoids: true);
        $totals = ExpenseRows::lineTotals($filter);

        // What was bought, paid or not. For only what is paid, this is the call to change (BillCosts).
        foreach (BillCosts::byAccount($vendor->id, $from, $to) as $account => $amount) {
            $totals[$account] = ($totals[$account] ?? Money::zero())->plus($amount);
        }

        $totals = array_filter($totals, static fn (Money $total): bool => ! $total->isZero());

        return [
            'contact' => $vendor,
            'default_account' => $vendor->defaultAccount,
            'from' => $from,
            'to' => $to,
            'on' => $on,
            'paid_this_year' => $this->paid->byContact(self::year($on))[$vendor->id] ?? Money::zero(),
            'paid_last_year' => $this->paid->byContact(self::year($on) - 1)[$vendor->id] ?? Money::zero(),
            'payables' => $this->payables($on)[$vendor->id] ?? Money::zero(),
            'by_account' => ExpenseList::byAccount($totals, Earnings::accounts()),
            'total' => Money::sum($totals),
            'documents' => $this->list->documents($filter),
        ];
    }

    /**
     * The vendors of these ids by name, 0 as the row with no vendor, last.
     *
     * @param  list<int>  $ids
     * @return list<array{contact_id: int|null, vendor: string|null}>
     */
    public static function named(array $ids): array
    {
        $rows = array_map(static fn (Contact $contact): array => ['contact_id' => $contact->id, 'vendor' => $contact->name], self::sorted(Contact::query()->get(['id', 'name'])->only($ids)->all()));

        return in_array(0, $ids, true) ? [...$rows, ['contact_id' => null, 'vendor' => null]] : $rows;
    }

    /**
     * By name, large and small letters alike, then in the order they were added: sorted here, so every engine gives the same order.
     *
     * @param  array<array-key, Contact>  $contacts
     * @return list<Contact>
     */
    private static function sorted(array $contacts): array
    {
        usort($contacts, static fn (Contact $a, Contact $b): int => [mb_strtolower($a->name), $a->id] <=> [mb_strtolower($b->name), $b->id]);

        return $contacts;
    }

    /** @return array<int, Money> what each contact is owed on payables, by id; below zero is owed by it */
    private function payables(string $on): array
    {
        return array_column(array_filter($this->byContact->on($on)->payables['rows'], static fn (array $row): bool => $row['contact_id'] !== null), 'amount', 'contact_id');
    }

    private static function year(string $on): int
    {
        return (int) substr(Dates::require($on), 0, 4);
    }
}
