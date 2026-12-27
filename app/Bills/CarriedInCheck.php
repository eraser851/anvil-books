<?php

namespace App\Bills;

use App\Ledger\Dates;
use App\Models\Contact;
use App\Models\VendorBill;
use App\Models\VendorCredit;
use UnexpectedValueException;

/**
 * The moving-in check (the bills plan's section E): for every vendor, the
 * carried-in bills less the carried-in credits are what the payables account
 * holds for it from before the payables start date. Until they are, what the
 * bills say is owed and what payables say differ, so the moving-in screen will
 * show each vendor's difference until it is zero. It warns; it stops nothing,
 * and it is no fault in anvil:documents:check, which says it in a note.
 *
 * Amounts are what is owed, so above zero when payables are in credit, as they
 * are when something is owed. Each row: the vendor, its carried-in bills and
 * credits as entered, the net of the two, what payables hold for it from
 * before that date, and the difference, payables less the net: above zero when
 * payables hold more than was carried in (a bill not entered yet), below zero
 * when less. Every vendor has a row, in id order, and so does any other
 * contact with a carried-in item or payables of that time.
 *
 * "From before" is PayablesLedger's, the reading of the documents check's note
 * (BillsCheck) too: payables as they stood the day before the start date, less
 * any entry of that time reversed since, and with the opening entry when the
 * books start on that date. An old entry reversed later leaves a carried-in
 * bill with nothing behind it, which this then shows, and which a carried-in
 * credit of the same amount puts right; so whenever every vendor matches, what
 * the bills say is owed today is what payables hold.
 */
final class CarriedInCheck
{
    public function __construct(
        private readonly PayablesSettings $settings,
        private readonly PayablesLedger $payables,
    ) {}

    /** The day the carried-in items are of: the day before the payables start date, or null while none is set. */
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
        $start = $this->settings->startDate();

        if ($start === null) {
            return [];
        }

        $bills = self::sums(VendorBill::query()->where('kind', VendorBill::KIND_CARRIED_IN)->toBase()->groupBy('contact_id')->selectRaw('contact_id, sum(total_minor) as total')->get());
        $credits = self::sums(VendorCredit::query()->where('kind', VendorCredit::KIND_CARRIED_IN)->toBase()->groupBy('contact_id')->selectRaw('contact_id, sum(total_minor) as total')->get());
        // A line of no contact is under 0, and is no vendor's.
        $payables = array_filter(array_diff_key($this->payables->read($start)['before'], [0 => 0]));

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
