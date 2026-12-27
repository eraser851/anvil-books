<?php

namespace App\Bills;

use App\Ledger\Dates;
use App\Models\Contact;
use App\Models\LedgerAccount;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * The moving-in check (the bills plan's section E): on the day before the
 * payables start date, for every vendor, the carried-in bills less the
 * carried-in credits are what the payables account holds for it in the
 * ledger. Until they are, what the bills say is owed and what payables say
 * differ from the first day, so the moving-in screen will show each vendor's
 * difference until it is zero. It warns; it stops nothing, and it is no fault
 * in anvil:documents:check, which says it in a note.
 *
 * Amounts are what is owed, so above zero when payables are in credit, as they
 * are when something is owed. Each row: the vendor, its carried-in bills and
 * credits as entered, the net of the two, payables for it on that day (every
 * line on the payables account dated on or before it that names the contact),
 * and the difference, payables less the net: above zero when payables hold
 * more than was carried in (a bill not entered yet), below zero when less.
 * Every vendor has a row, in id order, and so does any other contact with a
 * carried-in item or payables on that day.
 *
 * It reads payables as they stood on that day. An entry of that time reversed
 * by one dated later still counts here, and does not in the note of
 * anvil:documents:check (BillsCheck), which follows a reversal to its entry.
 */
final class CarriedInCheck
{
    public function __construct(private readonly PayablesSettings $settings) {}

    /** The day the check is made on: the day before the payables start date, or null while none is set. */
    public function on(): ?string
    {
        $start = $this->settings->startDate();

        return $start === null ? null : Dates::addDays($start, -1);
    }

    /**
     * The check, vendor by vendor, keyed by contact id in id order; empty
     * while no start date is set.
     *
     * @return array<int, array{contact_id: int, name: string, carried_in_bills: int, carried_in_credits: int, net: int, payables: int, difference: int}>
     */
    public function byVendor(): array
    {
        $on = $this->on();

        if ($on === null) {
            return [];
        }

        $bills = self::sums(VendorBill::query()->where('kind', VendorBill::KIND_CARRIED_IN)->toBase()->groupBy('contact_id')->selectRaw('contact_id, sum(total_minor) as total')->get());
        $credits = self::sums(VendorCredit::query()->where('kind', VendorCredit::KIND_CARRIED_IN)->toBase()->groupBy('contact_id')->selectRaw('contact_id, sum(total_minor) as total')->get());
        $account = LedgerAccount::query()->where('role', 'payables')->value('id');
        $payables = $account === null ? [] : self::sums(DB::table('ledger_lines')
            ->where('account_id', $account)
            ->whereNotNull('contact_id')
            ->where('entry_date', '<=', $on)
            ->groupBy('contact_id')
            ->selectRaw('contact_id, sum(amount_minor) as total')
            ->get());

        $rows = [];

        foreach (Contact::query()->where('is_vendor', true)->orWhereIn('id', array_keys($bills + $credits + $payables))->orderBy('id')->get(['id', 'name']) as $contact) {
            $net = ($bills[$contact->id] ?? 0) - ($credits[$contact->id] ?? 0);
            $held = -($payables[$contact->id] ?? 0);
            $rows[$contact->id] = [
                'contact_id' => $contact->id,
                'name' => $contact->name,
                'carried_in_bills' => $bills[$contact->id] ?? 0,
                'carried_in_credits' => $credits[$contact->id] ?? 0,
                'net' => $net,
                'payables' => $held,
                'difference' => $held - $net,
            ];
        }

        return $rows;
    }

    /** Whether every vendor matches: a start date is set and every difference is zero. */
    public function matches(): bool
    {
        return $this->on() !== null && array_filter(array_column($this->byVendor(), 'difference')) === [];
    }

    /**
     * Sums of whole cents as integers: SQLite gives an integer, MySQL and MariaDB a decimal string of digits.
     *
     * @param  iterable<object>  $rows  each with contact_id and total
     * @return array<int, int> contact id => total
     */
    private static function sums(iterable $rows): array
    {
        $sums = [];

        foreach ($rows as $row) {
            if (preg_match('/\A(-?\d+)(?:\.0+)?\z/', (string) $row->total, $digits) !== 1) {
                throw new UnexpectedValueException("A sum of whole cents was read as \"{$row->total}\".");
            }

            $sums[(int) $row->contact_id] = (int) $digits[1];
        }

        return $sums;
    }
}
