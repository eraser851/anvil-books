<?php

namespace App\Ledger\Reports;

use Anvil\Core\Money;
use App\Ledger\Dates;
use App\Models\Contact;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;

/**
 * Receivables and payables by contact on a date (the framework plan's
 * sections E and H): the lines dated on or before it on the account with the
 * receivables role, and on the one with the payables role, summed by the
 * contact each names. Only those two accounts: a vendor named on another
 * liability (a loan) is not a payable. Receivables are shown as owed to the
 * business (a debit), payables as owed by it (a credit); a contact's credit
 * (an overpayment) is below zero, in brackets. Each total equals its account
 * on the trial balance, since every line on those accounts names a contact;
 * a line that somehow names none is summed as "No contact" rather than lost.
 *
 * Contacts in the order they were added; contacts at zero left out.
 */
final class ByContact
{
    public function on(string $date): ByContactReport
    {
        Dates::require($date);

        return new ByContactReport($date, $this->side('receivables', $date), $this->side('payables', $date));
    }

    /**
     * @return array{account: LedgerAccount|null, rows: list<array{contact_id: int|null, contact: string, amount: Money}>, total: Money}
     */
    private function side(string $role, string $date): array
    {
        $account = LedgerAccount::query()->where('role', $role)->first();

        if ($account === null) {
            return ['account' => null, 'rows' => [], 'total' => Money::zero()];
        }

        $sums = DB::table('ledger_lines')
            ->where('account_id', $account->id)
            ->where('entry_date', '<=', $date)
            ->groupBy('contact_id')
            ->select('contact_id', DB::raw('SUM(amount_minor) AS total'))
            ->get();

        $names = Contact::query()->pluck('name', 'id')->all();
        $rows = [];
        $total = Money::zero();

        foreach ($sums->sortBy(static fn (object $row): int => $row->contact_id === null ? PHP_INT_MAX : (int) $row->contact_id) as $row) {
            $amount = Money::ofMinor((string) $row->total);
            $amount = $role === 'receivables' ? $amount : $amount->negated();

            if ($amount->isZero()) {
                continue;
            }

            $rows[] = [
                'contact_id' => $row->contact_id === null ? null : (int) $row->contact_id,
                'contact' => $row->contact_id === null ? 'No contact' : (string) ($names[(int) $row->contact_id] ?? ''),
                'amount' => $amount,
            ];
            $total = $total->plus($amount);
        }

        return ['account' => $account, 'rows' => $rows, 'total' => $total];
    }
}
